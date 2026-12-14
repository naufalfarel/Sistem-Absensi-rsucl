<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Position;
use App\Models\Setting;
use App\Models\SpecialLeaveCategory;
use App\Models\User;
use App\Support\LeaveQuotaHelper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveQuotaMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_can_monitor_leave_quotas_for_employees_and_pj_across_departments(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 09:00:00', 'Asia/Jakarta'));

        Setting::set('leave_reset_month', '1');
        Setting::set('leave_reset_day', '1');
        Setting::set('annual_leave_quota_days', '12');

        $deptOffice = Department::create([
            'name' => 'Keuangan',
            'count_sunday_in_leave' => false,
        ]);
        $deptShift24 = Department::create([
            'name' => 'Jeumpa B',
            'count_sunday_in_leave' => true,
        ]);
        $deptTransit = Department::create([
            'name' => 'Transit',
            'count_sunday_in_leave' => true,
        ]);

        $posStaff = Position::create(['name' => 'Staf Administrasi']);
        $posPj = Position::create(['name' => 'Kepala Ruangan']);

        $admin = User::factory()->create(['name' => 'Admin HR', 'role' => 'admin']);
        // Even if an admin accidentally has an employee row, quota monitor excludes admin accounts
        Employee::create([
            'user_id' => $admin->id,
            'department_id' => $deptOffice->id,
            'nik_ktp' => '1171000000000099',
            'status' => 'active',
        ]);

        // 1. Staf office dengan kuota standar 12 hari + 1 hari libur di tengah rentang cuti + pending + sakit
        $empOffice = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Siti Rahma', 'role' => 'employee'])->id,
            'department_id' => $deptOffice->id,
            'position_id' => $posStaff->id,
            'nik_ktp' => '1171000000000101',
            'status' => 'active',
        ]);

        // 2026-06-08 (Senin) s/d 2026-06-10 (Rabu), dengan 2026-06-09 Hari Libur => 2 hari terpakai
        Holiday::create([
            'name' => 'Libur Uji',
            'date' => '2026-06-09',
            'is_national' => true,
        ]);
        LeaveRequest::create([
            'employee_id' => $empOffice->id,
            'type' => 'cuti',
            'start_date' => '2026-06-08',
            'end_date' => '2026-06-12',
            'actual_end_date' => '2026-06-10', // dipersingkat jadi s/d 10 Juni
            'reason' => 'Keperluan keluarga',
            'status' => 'approved',
        ]);
        // Pending 1 hari (Kamis 18 Juni)
        LeaveRequest::create([
            'employee_id' => $empOffice->id,
            'type' => 'cuti',
            'start_date' => '2026-06-18',
            'end_date' => '2026-06-18',
            'reason' => 'Acara sekolah',
            'status' => 'pending',
        ]);
        // Sakit 2 hari -> tidak memotong kuota tahunan, tampil di sakit_days
        LeaveRequest::create([
            'employee_id' => $empOffice->id,
            'type' => 'sakit',
            'start_date' => '2026-05-04',
            'end_date' => '2026-05-05',
            'reason' => 'Demam',
            'status' => 'approved',
        ]);
        // Cuti khusus 1 hari -> tidak memotong kuota tahunan
        $specialCat = SpecialLeaveCategory::create(['name' => 'Melahirkan', 'is_active' => true]);
        LeaveRequest::create([
            'employee_id' => $empOffice->id,
            'type' => 'cuti_khusus',
            'special_leave_category_id' => $specialCat->id,
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-01',
            'reason' => 'Khusus',
            'status' => 'approved',
        ]);

        // 2. Staf unit 24 jam (Minggu & libur tetap dihitung) + custom quota 15
        $empShift = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Nadia Putri', 'role' => 'employee'])->id,
            'department_id' => $deptShift24->id,
            'position_id' => $posStaff->id,
            'nik_ktp' => '1171000000000102',
            'status' => 'active',
            'custom_leave_quota' => 15,
        ]);
        // 2026-06-07 (Minggu) s/d 2026-06-09 (Selasa, hari libur) => 3 hari di unit 24 jam
        LeaveRequest::create([
            'employee_id' => $empShift->id,
            'type' => 'cuti',
            'start_date' => '2026-06-07',
            'end_date' => '2026-06-09',
            'reason' => 'Urusan keluarga',
            'status' => 'approved',
        ]);

        // 3. PJ Bagian berkantor di Transit tetapi juga memimpin Jeumpa B (mengikuti kalender office)
        $pjUser = User::factory()->create([
            'name' => 'Fauzan PJ',
            'role' => 'pj_bagian',
            'pj_bagian_department_id' => $deptTransit->id,
            'count_sunday_work' => false,
        ]);
        $pjUser->pjDepartments()->sync([$deptTransit->id, $deptShift24->id]);
        $empPj = Employee::create([
            'user_id' => $pjUser->id,
            'department_id' => $deptTransit->id,
            'position_id' => $posPj->id,
            'nik_ktp' => '1171000000000103',
            'status' => 'active',
        ]);
        // 2026-06-07 (Minggu) s/d 2026-06-08 (Senin) => PJ pakai kalender office sehingga Minggu tidak dihitung = 1 hari
        LeaveRequest::create([
            'employee_id' => $empPj->id,
            'type' => 'cuti',
            'start_date' => '2026-06-07',
            'end_date' => '2026-06-08',
            'reason' => 'Cuti PJ',
            'status' => 'approved',
        ]);

        // Pastikan hasil bulkQuotaInfo identik 100% dengan quotaInfo() satuan
        $now = Carbon::now();
        foreach ([$empOffice, $empShift, $empPj] as $e) {
            $single = LeaveQuotaHelper::quotaInfo($e->fresh(['user', 'department']), $now);
            $bulk = LeaveQuotaHelper::bulkQuotaInfo(collect([$e->fresh(['user.pjDepartments', 'department'])]), $now)[$e->id];
            foreach (['quota', 'used', 'pending', 'remaining', 'period_start', 'period_label'] as $k) {
                $this->assertSame($single[$k], $bulk[$k]);
            }
        }

        Sanctum::actingAs($admin);

        // Semua pegawai + PJ
        $res = $this->getJson('/api/leave-requests/quota');
        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.default_quota', 12)
            ->assertJsonCount(3, 'data');

        $byId = collect($res->json('data'))->keyBy('employee_id');

        $this->assertSame(12, $byId[$empOffice->id]['quota']);
        $this->assertSame(2, $byId[$empOffice->id]['used']);
        $this->assertSame(1, $byId[$empOffice->id]['pending']);
        $this->assertSame(9, $byId[$empOffice->id]['remaining']);
        $this->assertSame(2, $byId[$empOffice->id]['sakit_days']);
        $this->assertSame(1, $byId[$empOffice->id]['cuti_khusus_days']);
        $this->assertFalse($byId[$empOffice->id]['is_pj']);

        $this->assertSame(15, $byId[$empShift->id]['quota']);
        $this->assertSame(3, $byId[$empShift->id]['used']);
        $this->assertSame(12, $byId[$empShift->id]['remaining']);
        $this->assertTrue($byId[$empShift->id]['is_custom_quota']);

        $this->assertTrue($byId[$empPj->id]['is_pj']);
        $this->assertSame('pj_bagian', $byId[$empPj->id]['role']);
        $this->assertSame(1, $byId[$empPj->id]['used']);
        $this->assertSame(11, $byId[$empPj->id]['remaining']);
        $this->assertCount(2, $byId[$empPj->id]['pj_departments']);

        // Filter khusus PJ Bagian saja
        $pjOnlyRes = $this->getJson('/api/leave-requests/quota?role=pj_bagian');
        $pjOnlyRes->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.employee_id', $empPj->id);

        // Filter unit Jeumpa B -> menampilkan staf Jeumpa B dan PJ yang memimpin Jeumpa B
        $deptRes = $this->getJson('/api/leave-requests/quota?department_id=' . $deptShift24->id);
        $deptRes->assertOk()->assertJsonCount(2, 'data');

        // Filter pencarian
        $searchRes = $this->getJson('/api/leave-requests/quota?search=Siti');
        $searchRes->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.employee_id', $empOffice->id);

        // Non-admin (PJ Bagian) tetap hanya bisa melihat kuota dirinya sendiri
        Sanctum::actingAs($pjUser);
        $selfRes = $this->getJson('/api/leave-requests/quota');
        $selfRes->assertOk()
            ->assertJsonPath('data.employee_id', $empPj->id)
            ->assertJsonPath('data.remaining', 11);
    }
}

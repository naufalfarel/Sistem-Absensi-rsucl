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

    public function test_calendar_correction_removes_only_the_unused_old_seed_entry(): void
    {
        $migration = require database_path('migrations/2026_12_23_100000_correct_rsucl_december_holiday.php');
        Holiday::create(['name' => 'Cuti Bersama Hari Raya Natal', 'date' => '2026-12-24']);
        Holiday::create(['name' => 'Cuti Bersama Natal', 'date' => '2026-12-25']);
        $migration->up();
        $this->assertSame(['2026-12-24', '2026-12-26'], LeaveQuotaHelper::effectiveDates('2026-12-24', '2026-12-26'));

        $manual = Holiday::create(['name' => 'Libur khusus RSUCL', 'date' => '2026-12-24']);
        $migration->up();
        $this->assertModelExists($manual);
    }

    public function test_seed_and_sync_keep_only_december_25_as_a_holiday_in_the_requested_range(): void
    {
        $this->seed(\Database\Seeders\HolidaySeeder::class);
        $dates = fn () => LeaveQuotaHelper::effectiveDates('2026-12-24', '2026-12-26');
        $this->assertSame(['2026-12-24', '2026-12-26'], $dates());

        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([
            '2026-12-24' => ['holiday' => true, 'summary' => ['Cuti Bersama Hari Raya Natal']],
            '2026-12-25' => ['holiday' => true, 'summary' => ['Cuti Bersama Natal']],
            '2026-12-26' => ['holiday' => true, 'summary' => ['Libur']],
        ])]);
        \App\Support\HolidaySyncer::sync(2026);
        $this->assertSame(['2026-12-24', '2026-12-26'], $dates());
    }

    public function test_december_leave_dates_and_balances_before_and_after_approval(): void
    {
        Carbon::setTestNow('2026-12-22 09:00:00');
        $employee = Employee::create([
            'user_id' => User::factory()->create(['role' => 'employee'])->id,
            'nik_ktp' => 'TEST-DEC-01', 'status' => 'active',
        ]);
        $holiday = Holiday::create(['name' => 'Cuti Bersama Natal', 'date' => '2026-12-25']);
        $create = fn ($start, $end, $status, $type = 'cuti') => LeaveRequest::create([
            'employee_id' => $employee->id, 'type' => $type, 'status' => $status,
            'start_date' => $start, 'end_date' => $end, 'reason' => 'Uji',
        ]);
        $leave = $create('2026-12-24', '2026-12-26', 'pending');
        $create('2026-11-26', '2026-11-30', 'approved');
        $create('2026-12-07', '2026-12-09', 'approved', 'sakit');
        $create('2027-04-05', '2027-04-06', 'pending');

        Sanctum::actingAs($employee->user);
        $this->getJson('/api/leave-requests/quota')->assertOk()
            ->assertJsonPath('data.used', 4)->assertJsonPath('data.pending', 2)
            ->assertJsonPath('data.remaining', 6)->assertJsonPath('data.holiday_dates', ['2026-12-25']);

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $list = $this->getJson('/api/leave-requests')->assertOk()->json('data');
        $row = collect($list)->firstWhere('id', $leave->id);
        $this->assertSame(['2026-12-24', '2026-12-26'], $row['effective_dates']);
        $this->assertSame(6, $row['employee']['quota_info']['remaining']);
        $this->putJson("/api/leave-requests/{$leave->id}/approve")->assertOk()
            ->assertJsonPath('data.employee.quota_info.used', 6)
            ->assertJsonPath('data.employee.quota_info.pending', 0)
            ->assertJsonPath('data.employee.quota_info.remaining', 6);
        $this->assertSame(['2026-12-24', '2026-12-26'], \App\Models\Attendance::orderBy('date')
            ->get()->map(fn ($r) => Carbon::parse($r->date)->toDateString())->all());

        $edit = "/api/leave-requests/{$leave->id}/edit-admin";
        $this->putJson($edit, ['type' => 'cuti', 'start_date' => '2026-12-24', 'end_date' => '2026-12-24'])
            ->assertOk()->assertJsonPath('data.employee.quota_info.remaining', 7);
        $this->assertSame(1, \App\Models\Attendance::count());
        $this->putJson($edit, ['type' => 'cuti', 'start_date' => '2026-12-24', 'end_date' => '2026-12-26'])
            ->assertOk()->assertJsonPath('data.employee.quota_info.remaining', 6);
        $this->assertSame(2, \App\Models\Attendance::count());

        $holiday->holidayWorkAssignments()->create(['employee_id' => $employee->id]);
        $this->assertSame(3, $leave->fresh()->days);
        $this->assertSame(7, LeaveQuotaHelper::bulkQuotaInfo(collect([$employee]), now())[$employee->id]['used']);
    }

    public function test_shortened_leave_and_annual_reset_limit_both_monthly_and_annual_totals(): void
    {
        Setting::set('leave_reset_month', '1');
        $employee = Employee::create([
            'user_id' => User::factory()->create(['role' => 'employee'])->id,
            'nik_ktp' => 'TEST-DEC-02', 'status' => 'active', 'custom_leave_quota' => 2,
        ]);
        LeaveRequest::create([
            'employee_id' => $employee->id, 'type' => 'cuti', 'status' => 'approved',
            'start_date' => '2026-12-31', 'end_date' => '2027-01-05',
            'actual_end_date' => '2027-01-01', 'reason' => 'Uji',
        ]);
        foreach (['2026-12-31', '2027-01-01'] as $day) {
            $date = Carbon::parse($day);
            $this->assertSame(1, LeaveQuotaHelper::committedDaysInMonth($employee, $date->year, $date->month));
            $this->assertSame(1, LeaveQuotaHelper::remainingDays($employee, $date));
            $this->assertSame(1, LeaveQuotaHelper::bulkQuotaInfo(collect([$employee]), $date)[$employee->id]['remaining']);
        }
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

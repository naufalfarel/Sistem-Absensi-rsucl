<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Schedule;
use App\Models\User;
use App\Services\AbsenceReconciliationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AlphaAccumulationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_employee_becomes_alpha_only_after_the_checkin_window_closes(): void
    {
        $employee = $this->createScheduledEmployee();
        $service = app(AbsenceReconciliationService::class);

        Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(0, $service->reconcileDate('2026-10-06'));
        $this->assertDatabaseMissing('attendance', [
            'employee_id' => $employee->id,
            'date' => '2026-10-06',
            'status' => 'alpha',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-10-06 13:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $service->reconcileDate('2026-10-06'));
        $this->assertSame(0, $service->reconcileDate('2026-10-06'));
        $this->assertDatabaseHas('attendance', [
            'employee_id' => $employee->id,
            'date' => '2026-10-06',
            'status' => 'alpha',
        ]);
    }

    public function test_dashboard_summary_persists_and_accumulates_alpha(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-06 13:00:00', 'Asia/Jakarta'));
        $employee = $this->createScheduledEmployee();
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);

        $this->getJson('/api/reports/summary?month=10&year=2026')
            ->assertOk()
            ->assertJsonPath('data.today.alpha', 1)
            ->assertJsonPath('data.this_month.alpha', 1);

        $this->assertSame(1, Attendance::where('employee_id', $employee->id)
            ->whereDate('date', '2026-10-06')
            ->where('status', 'alpha')
            ->count());

        $this->getJson('/api/reports/summary?month=10&year=2026')
            ->assertOk()
            ->assertJsonPath('data.today.alpha', 1)
            ->assertJsonPath('data.this_month.alpha', 1);

        $this->assertDatabaseCount('attendance', 1);
    }

    public function test_approved_leave_and_off_shift_are_not_counted_as_alpha(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-06 13:00:00', 'Asia/Jakarta'));
        $workingEmployee = $this->createScheduledEmployee();
        $leaveEmployee = $this->createScheduledEmployee();
        LeaveRequest::create([
            'employee_id' => $leaveEmployee->id,
            'type' => 'cuti',
            'start_date' => '2026-10-06',
            'end_date' => '2026-10-06',
            'reason' => 'Cuti disetujui',
            'status' => 'approved',
        ]);
        $offEmployee = $this->createScheduledEmployee('Libur / OFF');

        $this->assertSame(1, app(AbsenceReconciliationService::class)->reconcileDate('2026-10-06'));
        $this->assertDatabaseHas('attendance', [
            'employee_id' => $workingEmployee->id,
            'status' => 'alpha',
        ]);
        $this->assertDatabaseMissing('attendance', ['employee_id' => $leaveEmployee->id]);
        $this->assertDatabaseMissing('attendance', ['employee_id' => $offEmployee->id]);
    }

    public function test_all_today_and_reconcile_convert_reguler_fallback_parent_and_english_day_staff_to_alpha_after_cutoff(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $deptAsuransi = Department::create(['name' => 'Asuransi']);
        $deptIgd = Department::create(['name' => 'IGD']);

        $parentOffice = Schedule::create([
            'name' => 'Administrasi / Staff Office',
            'start_time' => null,
            'end_time' => null,
            'parent_id' => null,
            'status' => 'approved',
        ]);
        $childWeekday = Schedule::create([
            'name' => "Normal Senin s/d Jum'at (08:30-17:00)",
            'start_time' => '08:30:00',
            'end_time' => '17:00:00',
            'checkin_window_end_time' => '12:45:00',
            'parent_id' => $parentOffice->id,
            'status' => 'approved',
        ]);
        Schedule::create([
            'name' => 'Sabtu (08:30-13:00)',
            'start_time' => '08:30:00',
            'end_time' => '13:00:00',
            'checkin_window_end_time' => '10:45:00',
            'parent_id' => $parentOffice->id,
            'status' => 'approved',
        ]);
        $offSchedule = Schedule::create([
            'name' => 'Libur / OFF',
            'start_time' => '00:00:00',
            'end_time' => '00:00:00',
            'parent_id' => null,
            'status' => 'approved',
        ]);

        // 1. Pegawai kantor tanpa baris eksplisit employee_schedule (Prioritas 3 fallback ke Administrasi / Staff Office)
        $officeEmp = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Izzi Islamiati Tara', 'role' => 'employee'])->id,
            'department_id' => $deptAsuransi->id,
            'nik_ktp' => 'ALPHA-OFFICE-001',
            'join_date' => '2026-01-01',
            'status' => 'active',
        ]);

        // 2. Pegawai dengan parent schedule di employee_schedule memakai nama hari bahasa Inggris ('Thursday')
        $parentEmp = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Pegawai Parent EN', 'role' => 'employee'])->id,
            'department_id' => $deptIgd->id,
            'nik_ktp' => 'ALPHA-PARENT-002',
            'join_date' => '2026-01-01',
            'status' => 'active',
        ]);
        $parentEmp->schedules()->attach($parentOffice->id, ['day_of_week' => 'Thursday', 'work_date' => null]);

        // 3. Pegawai eksplisit Libur / OFF di hari Kamis (tidak boleh jatuh ke Prioritas 3)
        $offEmp = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Pegawai Libur Kamis', 'role' => 'employee'])->id,
            'department_id' => $deptAsuransi->id,
            'nik_ktp' => 'ALPHA-OFF-003',
            'join_date' => '2026-01-01',
            'status' => 'active',
        ]);
        $offEmp->schedules()->attach($offSchedule->id, ['day_of_week' => 'Kamis', 'work_date' => null]);

        // 4. Pegawai cuti khusus disetujui di hari Kamis (harus tampil cuti_khusus, bukan belum_hadir / alpha)
        $leaveEmp = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Pegawai Cuti Khusus', 'role' => 'employee'])->id,
            'department_id' => $deptAsuransi->id,
            'nik_ktp' => 'ALPHA-LEAVE-004',
            'join_date' => '2026-01-01',
            'status' => 'active',
        ]);
        LeaveRequest::create([
            'employee_id' => $leaveEmp->id,
            'type' => 'cuti_khusus',
            'start_date' => '2026-12-17',
            'end_date' => '2026-12-17',
            'reason' => 'Cuti menikah',
            'status' => 'approved',
        ]);

        Sanctum::actingAs($admin);

        // Sebelum jam tutup absen (10:00 WIB) -> masih belum_hadir, belum menjadi alpha
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Jakarta'));
        $morningRes = $this->getJson('/api/attendance/all-today');
        $morningRes->assertOk();
        $morningByEmp = collect($morningRes->json('data'))->keyBy('employee.id');
        $this->assertSame('belum_hadir', $morningByEmp[$officeEmp->id]['status']);
        $this->assertSame("Normal Senin s/d Jum'at (08:30-17:00)", $morningByEmp[$officeEmp->id]['shift_name']);
        $this->assertSame('belum_hadir', $morningByEmp[$parentEmp->id]['status']);
        $this->assertSame('tidak_ada_shift', $morningByEmp[$offEmp->id]['status']);
        $this->assertSame('cuti_khusus', $morningByEmp[$leaveEmp->id]['status']);
        $this->assertDatabaseMissing('attendance', ['employee_id' => $officeEmp->id, 'date' => '2026-12-17']);

        // Setelah jam kerja/window berakhir (20:26 WIB) -> officeEmp & parentEmp wajib otomatis masuk Alpha
        Carbon::setTestNow(Carbon::parse('2026-12-17 20:26:00', 'Asia/Jakarta'));
        $eveningRes = $this->getJson('/api/attendance/all-today');
        $eveningRes->assertOk();
        $eveningByEmp = collect($eveningRes->json('data'))->keyBy('employee.id');
        $this->assertSame('alpha', $eveningByEmp[$officeEmp->id]['status']);
        $this->assertSame("Normal Senin s/d Jum'at (08:30-17:00)", $eveningByEmp[$officeEmp->id]['shift_name']);
        $this->assertSame('alpha', $eveningByEmp[$parentEmp->id]['status']);
        $this->assertSame('tidak_ada_shift', $eveningByEmp[$offEmp->id]['status']);
        $this->assertSame('cuti_khusus', $eveningByEmp[$leaveEmp->id]['status']);

        $this->assertDatabaseHas('attendance', [
            'employee_id' => $officeEmp->id,
            'schedule_id' => $childWeekday->id,
            'date' => '2026-12-17',
            'status' => 'alpha',
        ]);
        $this->assertDatabaseHas('attendance', [
            'employee_id' => $parentEmp->id,
            'schedule_id' => $childWeekday->id,
            'date' => '2026-12-17',
            'status' => 'alpha',
        ]);
        $this->assertDatabaseMissing('attendance', ['employee_id' => $offEmp->id, 'date' => '2026-12-17']);
        $this->assertDatabaseMissing('attendance', ['employee_id' => $leaveEmp->id, 'date' => '2026-12-17']);
    }

    private function createScheduledEmployee(string $scheduleName = 'Shift Pagi'): Employee
    {
        $department = Department::create(['name' => 'Rawat Jalan']);
        $user = User::factory()->create(['role' => 'employee']);
        $employee = Employee::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'nik_ktp' => 'ALPHA-'.uniqid(),
            'join_date' => '2026-01-01',
            'status' => 'active',
        ]);
        $schedule = Schedule::create([
            'name' => $scheduleName,
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'checkin_window_end_time' => '12:30:00',
            'color' => '#16A34A',
            'icon' => 'sun',
            'shift_type' => 'normal',
            'status' => 'approved',
        ]);
        $employee->schedules()->attach($schedule->id, [
            'day_of_week' => 'Selasa',
            'work_date' => null,
        ]);

        return $employee;
    }
}

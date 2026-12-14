<?php

namespace Tests\Feature;

use App\Models\AssignmentLetter;
use App\Models\Attendance;
use App\Models\Department;
use App\Models\DisciplinarySanction;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\ResignationRequest;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\User;
use App\Support\AttendanceRules;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportExportsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_attendance_history_and_monthly_rekap_handle_work_date_roster_and_overnight_shift(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

        $admin = User::factory()->create(['role' => 'admin']);
        $dept = Department::create(['name' => 'IGD']);

        $rosterUser = User::factory()->create(['name' => 'Perawat Roster', 'role' => 'employee']);
        $rosterEmployee = Employee::create([
            'user_id' => $rosterUser->id,
            'department_id' => $dept->id,
            'nik_ktp' => '1100110011000001',
            'status' => 'active',
        ]);

        $nightShift = Schedule::create([
            'name' => 'Shift Malam',
            'start_time' => '20:00:00',
            'end_time' => '08:00:00',
        ]);

        // Prioritas 1 roster pada tanggal 2026-11-01 (hari Minggu) tanpa jadwal mingguan Prioritas 2
        DB::table('employee_schedule')->insert([
            'employee_id' => $rosterEmployee->id,
            'schedule_id' => $nightShift->id,
            'day_of_week' => null,
            'work_date' => '2026-11-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Attendance::create([
            'employee_id' => $rosterEmployee->id,
            'schedule_id' => $nightShift->id,
            'date' => '2026-11-01',
            'check_in' => '20:00:00',
            'check_out' => '08:00:00',
            'status' => 'hadir',
        ]);

        // Juga test hari ini (2026-11-25) untuk employee dengan roster agar cabang isToday() juga teruji
        DB::table('employee_schedule')->insert([
            'employee_id' => $rosterEmployee->id,
            'schedule_id' => $nightShift->id,
            'day_of_week' => null,
            'work_date' => '2026-11-25',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($admin);

        $historyRes = $this->getJson('/api/attendance/history?month=11&year=2026');
        $historyRes->assertOk()->assertJson(['success' => true]);

        $nov1 = collect($historyRes->json('data'))
            ->first(fn ($row) => ($row['employee_id'] ?? null) === $rosterEmployee->id && ($row['date'] ?? null) === '2026-11-01');
        $this->assertNotNull($nov1);
        $this->assertSame(720, $nov1['duration_min']);

        $rekapRes = $this->getJson('/api/reports/monthly-rekap?month=11&year=2026');
        $rekapRes->assertOk()->assertJson(['success' => true]);

        $empRekap = collect($rekapRes->json('data'))
            ->firstWhere('nik_ktp', '1100110011000001');
        $this->assertNotNull($empRekap);
        $this->assertSame(720, $empRekap['duration_min']);
        $this->assertSame(1, $empRekap['hadir']);
    }

    public function test_lateness_rekap_filters_by_department_id_and_department_name(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

        $admin = User::factory()->create(['role' => 'admin']);
        $deptA = Department::create(['name' => 'Poli Anak']);
        $deptB = Department::create(['name' => 'Poli Umum']);

        $shift = Schedule::create([
            'name' => 'Pagi',
            'start_time' => '08:00:00',
            'end_time' => '15:00:00',
        ]);

        $empA = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Pegawai A', 'role' => 'employee'])->id,
            'department_id' => $deptA->id,
            'nik_ktp' => '1100220033000001',
            'status' => 'active',
        ]);
        $empB = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Pegawai B', 'role' => 'employee'])->id,
            'department_id' => $deptB->id,
            'nik_ktp' => '1100220033000002',
            'status' => 'active',
        ]);

        Attendance::create([
            'employee_id' => $empA->id,
            'schedule_id' => $shift->id,
            'date' => '2026-11-10',
            'check_in' => '08:20:00',
            'status' => 'telat',
        ]);
        Attendance::create([
            'employee_id' => $empB->id,
            'schedule_id' => $shift->id,
            'date' => '2026-11-10',
            'check_in' => '08:30:00',
            'status' => 'telat',
        ]);

        Sanctum::actingAs($admin);

        // Filter menggunakan ID unit kerja (format default MonthYearDeptFilter)
        $byId = $this->getJson('/api/reports/lateness?month=11&year=2026&department=' . $deptA->id);
        $byId->assertOk()->assertJson(['success' => true]);
        $recordsById = $byId->json('data.records');
        $this->assertCount(1, $recordsById);
        $this->assertSame('1100220033000001', $recordsById[0]['nik_ktp']);

        // Filter menggunakan nama unit kerja
        $byName = $this->getJson('/api/reports/lateness?month=11&year=2026&department=' . urlencode('Poli Umum'));
        $byName->assertOk()->assertJson(['success' => true]);
        $recordsByName = $byName->json('data.records');
        $this->assertCount(1, $recordsByName);
        $this->assertSame('1100220033000002', $recordsByName[0]['nik_ktp']);
    }

    public function test_excel_binary_exports_succeed_with_invalid_logo_or_empty_department(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $emptyDept = Department::create(['name' => 'Unit Kosong']);
        $deptWithStaff = Department::create(['name' => 'Seulanga']);

        Employee::create([
            'user_id' => User::factory()->create(['name' => 'Pegawai Uji', 'role' => 'employee'])->id,
            'department_id' => $deptWithStaff->id,
            'nik_ktp' => '1100330044000001',
            'status' => 'active',
        ]);

        // Simulasikan custom logo dengan ekstensi tidak didukung PhpSpreadsheet / file hilang
        Setting::set('logo_url', '/storage/logos/custom-logo.webp');

        Sanctum::actingAs($admin);

        // Empty department filter -> 0 data rows ($highestRow = 6) harus tetap valid tanpa error range
        $empExportEmpty = $this->get('/api/reports/employees/export?department_id=' . $emptyDept->id);
        $empExportEmpty->assertOk();
        $this->assertNotEmpty($empExportEmpty->streamedContent());

        foreach ([
            '/api/reports/employees/export',
            '/api/reports/vehicles/export',
            '/api/reports/social-media/export',
            '/api/reports/faskes/export',
        ] as $endpoint) {
            $res = $this->get($endpoint);
            $res->assertOk();
            $this->assertNotEmpty($res->streamedContent());
        }
    }

    public function test_admin_hr_rekap_and_attendance_pagination_limits_support_full_export(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

        $admin = User::factory()->create(['role' => 'admin']);
        $dept = Department::create(['name' => 'Jeumpa B']);
        $employee = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Pegawai SDM', 'role' => 'employee'])->id,
            'department_id' => $dept->id,
            'nik_ktp' => '1100440055000001',
            'status' => 'active',
        ]);

        for ($i = 1; $i <= 18; $i++) {
            AssignmentLetter::create([
                'employee_id' => $employee->id,
                'title' => "Surat Tugas {$i}",
                'issuing_institution' => 'RSUCL',
                'purpose' => 'Pelatihan',
                'start_date' => '2026-11-05',
                'end_date' => '2026-11-06',
                'document_url' => '/storage/dummy.pdf',
                'status' => 'approved',
            ]);

            ResignationRequest::create([
                'employee_id' => $employee->id,
                'request_date' => '2026-11-10',
                'effective_date' => '2026-12-15',
                'notice_days' => 35,
                'reason' => "Alasan {$i}",
                'status' => 'approved',
            ]);

            DisciplinarySanction::create([
                'employee_id' => $employee->id,
                'type' => 'teguran',
                'admin_note' => "Catatan {$i}",
                'created_by' => $admin->id,
            ]);
        }

        // Buat 20 pegawai absen pada tanggal 2026-11-10 untuk uji /api/attendance?per_page=1000
        for ($i = 1; $i <= 20; $i++) {
            $u = User::factory()->create(['name' => "Staf {$i}", 'role' => 'employee']);
            $e = Employee::create([
                'user_id' => $u->id,
                'department_id' => $dept->id,
                'nik_ktp' => sprintf('110055006600%04d', $i),
                'status' => 'active',
            ]);
            Attendance::create([
                'employee_id' => $e->id,
                'date' => '2026-11-10',
                'check_in' => '08:00:00',
                'status' => 'hadir',
            ]);
        }

        Sanctum::actingAs($admin);

        foreach ([
            '/api/assignment-letters?start_date=2026-11-01&end_date=2026-11-30&per_page=9999',
            '/api/resignation-requests?status=approved&per_page=9999',
            '/api/disciplinary-sanctions?per_page=9999',
        ] as $url) {
            $res = $this->getJson($url);
            $res->assertOk()->assertJson(['success' => true]);
            $this->assertCount(18, $res->json('data'), "Endpoint {$url} tidak boleh terpotong di 15 item.");
            $this->assertSame(9999, $res->json('meta.per_page'));
        }

        $attRes = $this->getJson('/api/attendance?date=2026-11-10&per_page=1000');
        $attRes->assertOk()->assertJson(['success' => true]);
        $this->assertSame(1000, $attRes->json('meta.per_page'));
        $this->assertGreaterThanOrEqual(20, count($attRes->json('data')));
    }

    public function test_december_2026_history_and_monthly_rekap_avoid_n_plus_one_queries_for_incomplete_attendance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'Asia/Jakarta'));

        $admin = User::factory()->create(['role' => 'admin']);
        $deptUmum = Department::create(['name' => 'Umum']);
        $deptPoli = Department::create(['name' => 'Poli Kebidanan']);

        $parentReguler = Schedule::create([
            'name' => 'Reguler RS',
            'start_time' => null,
            'end_time' => null,
            'parent_id' => null,
        ]);
        Schedule::create([
            'name' => 'Senin-Jumat',
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'parent_id' => $parentReguler->id,
        ]);
        Schedule::create([
            'name' => 'Sabtu Khusus',
            'start_time' => '08:00:00',
            'end_time' => '13:00:00',
            'parent_id' => $parentReguler->id,
        ]);

        Holiday::create([
            'date' => '2026-12-25',
            'name' => 'Hari Raya Natal',
        ]);

        $employees = [];
        for ($i = 1; $i <= 15; $i++) {
            $u = User::factory()->create(['name' => sprintf('Pegawai %02d', $i), 'role' => 'employee']);
            $emp = Employee::create([
                'user_id' => $u->id,
                'department_id' => $i <= 8 ? $deptUmum->id : $deptPoli->id,
                'nik_ktp' => sprintf('110099880000%04d', $i),
                'status' => 'active',
            ]);

            foreach (['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'] as $dayName) {
                $emp->schedules()->attach($parentReguler->id, ['day_of_week' => $dayName]);
            }

            // Lupa checkout pada 2026-12-01 (tanpa schedule_id) dan aktif sedang shift pada 2026-12-11
            Attendance::create([
                'employee_id' => $emp->id,
                'schedule_id' => null,
                'date' => '2026-12-01',
                'check_in' => '08:02:00',
                'check_out' => null,
                'status' => 'hadir',
            ]);

            if ($i <= 10) {
                Attendance::create([
                    'employee_id' => $emp->id,
                    'schedule_id' => null,
                    'date' => '2026-12-11',
                    'check_in' => '08:00:00',
                    'check_out' => null,
                    'status' => 'hadir',
                ]);
            }

            $employees[] = $emp;
        }

        // Pegawai #1 punya pulang cepat, kerja libur, cuti lintas bulan diperpendek, dan pengajuan lembur
        $firstEmp = $employees[0];
        Attendance::create([
            'employee_id' => $firstEmp->id,
            'date' => '2026-12-04',
            'check_in' => '08:00:00',
            'check_out' => '15:00:00',
            'status' => 'hadir',
            'is_early_checkout' => true,
            'is_holiday_work' => true,
        ]);

        LeaveRequest::create([
            'employee_id' => $employees[1]->id,
            'type' => 'cuti',
            'start_date' => '2026-11-30',
            'end_date' => '2026-12-05',
            'actual_end_date' => '2026-12-03',
            'reason' => 'Cuti tahunan',
            'status' => 'approved',
        ]);

        OvertimeRequest::create([
            'employee_id' => $firstEmp->id,
            'date' => '2026-12-07',
            'reason' => 'Lembur sore',
            'photo_url' => '/storage/dummy.jpg',
            'location_note' => 'RSUCL',
            'status' => 'approved',
            'start_time' => '17:00',
            'end_time' => '19:00',
        ]);

        OvertimeRequest::create([
            'employee_id' => $firstEmp->id,
            'date' => '2026-12-08',
            'reason' => 'Input jam invalid',
            'photo_url' => '/storage/dummy.jpg',
            'location_note' => 'RSUCL',
            'status' => 'approved',
            'start_time' => '99:99',
            'end_time' => 'invalid',
        ]);

        Sanctum::actingAs($admin);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $historyRes = $this->getJson('/api/attendance/history?month=12&year=2026');
        $historyQueries = count(DB::getQueryLog());

        $historyRes->assertOk()->assertJson(['success' => true]);
        $this->assertLessThanOrEqual(25, $historyQueries, "History bulanan tidak boleh memicu N+1 query (tercatat {$historyQueries} query).");

        $historyData = collect($historyRes->json('data'));
        $dec1 = $historyData->first(fn ($r) => $r['employee_id'] === $firstEmp->id && $r['date'] === '2026-12-01');
        $dec11CheckedIn = $historyData->first(fn ($r) => $r['employee_id'] === $firstEmp->id && $r['date'] === '2026-12-11');
        $dec11NotCheckedIn = $historyData->first(fn ($r) => $r['employee_id'] === $employees[12]->id && $r['date'] === '2026-12-11');

        $this->assertNotNull($dec1);
        $this->assertSame('tidak_lengkap', $dec1['display_status']);
        $this->assertNotNull($dec11CheckedIn);
        $this->assertSame('hadir', $dec11CheckedIn['display_status']);
        $this->assertNotNull($dec11NotCheckedIn);
        $this->assertSame('belum_hadir', $dec11NotCheckedIn['status']);

        DB::flushQueryLog();
        $rekapRes = $this->getJson('/api/reports/monthly-rekap?month=12&year=2026');
        $rekapQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $rekapRes->assertOk()->assertJson(['success' => true]);
        $this->assertLessThanOrEqual(25, $rekapQueries, "Monthly rekap tidak boleh memicu N+1 query (tercatat {$rekapQueries} query).");

        $firstRekap = collect($rekapRes->json('data'))->firstWhere('nik_ktp', $firstEmp->nik_ktp);
        $secondRekap = collect($rekapRes->json('data'))->firstWhere('nik_ktp', $employees[1]->nik_ktp);
        $this->assertNotNull($firstRekap);
        $this->assertSame(120, $firstRekap['overtime_minutes']);
        $this->assertSame(1, $firstRekap['early_checkout_count']);
        $this->assertSame(1, $firstRekap['holiday_work_days']);
        $this->assertNotNull($secondRekap);
        $this->assertSame(2, $secondRekap['cuti']); // 2 Dec & 3 Dec (1 Dec sudah memiliki attendance)
    }

    public function test_monthly_reports_handle_malformed_schedule_and_overtime_times_gracefully(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'Asia/Jakarta'));

        $admin = User::factory()->create(['role' => 'admin']);
        $dept = Department::create(['name' => 'Laboratorium']);
        $empUser = User::factory()->create(['name' => 'Analis Lab', 'role' => 'employee']);
        $emp = Employee::create([
            'user_id' => $empUser->id,
            'department_id' => $dept->id,
            'nik_ktp' => '1100776655440001',
            'status' => 'active',
        ]);

        // Simpan schedule dengan format waktu tidak valid via raw insert (bypass mutator/validasi request)
        $badSchedId = DB::table('schedules')->insertGetId([
            'name' => 'Shift Malam Khusus',
            'start_time' => '24:00:00',
            'end_time' => 'invalid-time',
            'checkin_window_end_time' => 'bad-window',
            'shift_type' => 'normal',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $emp->schedules()->attach($badSchedId, ['day_of_week' => 'Jumat']);
        $emp->schedules()->attach($badSchedId, ['day_of_week' => 'Kamis']);

        $attOpen = Attendance::create([
            'employee_id' => $emp->id,
            'schedule_id' => $badSchedId,
            'date' => '2026-12-10',
            'check_in' => '20:00:00',
            'check_out' => null,
            'status' => 'hadir',
        ]);

        $this->assertTrue(AttendanceRules::isAttendanceIncomplete(
            $attOpen->load('schedule'),
            $emp,
            Carbon::parse('2026-12-11 18:00:00', 'Asia/Jakarta')
        ));

        Sanctum::actingAs($admin);

        // Pada Jumat 2026-12-11 pegawai belum absen -> memicu cabang $date->isToday() dengan schedule waktu malformed
        $this->getJson('/api/attendance/history?month=12&year=2026')
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->getJson('/api/reports/monthly-rekap?month=12&year=2026')
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_status_summary_and_history_report_available_schedules_and_filters_by_schedule(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'Asia/Jakarta'));

        $admin = User::factory()->create(['role' => 'admin']);
        $deptPoli = Department::create(['name' => 'Poli Anak']);
        $deptIgd = Department::create(['name' => 'IGD']);

        $parentReguler = Schedule::create([
            'name' => 'Reguler RS',
            'start_time' => null,
            'end_time' => null,
            'parent_id' => null,
        ]);
        $childWeekday = Schedule::create([
            'name' => 'Reguler Senin-Jumat',
            'start_time' => '08:30:00',
            'end_time' => '17:00:00',
            'parent_id' => $parentReguler->id,
        ]);
        Schedule::create([
            'name' => 'Sabtu',
            'start_time' => '08:30:00',
            'end_time' => '14:00:00',
            'parent_id' => $parentReguler->id,
        ]);

        $shiftPagi = Schedule::create([
            'name' => 'Shift Pagi',
            'start_time' => '08:00:00',
            'end_time' => '14:00:00',
        ]);
        $shiftMalam = Schedule::create([
            'name' => 'Shift Malam',
            'start_time' => '20:00:00',
            'end_time' => '08:00:00',
        ]);
        $shiftLibur = Schedule::create([
            'name' => 'Libur / OFF',
            'start_time' => null,
            'end_time' => null,
        ]);

        $mkEmp = function (string $name, Department $dept) {
            return Employee::create([
                'user_id' => User::factory()->create(['name' => $name, 'role' => 'employee'])->id,
                'department_id' => $dept->id,
                'nik_ktp' => 'SCHED-'.uniqid(),
                'status' => 'active',
            ]);
        };

        $emp1 = $mkEmp('Pegawai Satu', $deptPoli);
        $emp2 = $mkEmp('Pegawai Dua', $deptPoli);
        $emp3 = $mkEmp('Pegawai Tiga', $deptIgd);
        $emp4 = $mkEmp('Pegawai Empat', $deptIgd);
        $emp5 = $mkEmp('Pegawai Lima', $deptIgd);
        $emp6 = $mkEmp('Pegawai Enam', $deptIgd);

        $emp1->schedules()->attach($parentReguler->id, ['day_of_week' => 'Jumat']);
        $emp2->schedules()->attach($parentReguler->id, ['day_of_week' => 'Jumat']);
        $emp3->schedules()->attach($shiftPagi->id, ['day_of_week' => 'Jumat']);
        $emp5->schedules()->attach($shiftPagi->id, ['day_of_week' => 'Jumat']);
        $emp6->schedules()->attach($shiftPagi->id, ['day_of_week' => 'Jumat']);

        // Roster spesifik tanggal 2026-12-11 (Jumat): emp4 Shift Malam, emp5 override Libur / OFF
        DB::table('employee_schedule')->insert([
            [
                'employee_id' => $emp4->id,
                'schedule_id' => $shiftMalam->id,
                'day_of_week' => null,
                'work_date' => '2026-12-11',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'employee_id' => $emp5->id,
                'schedule_id' => $shiftLibur->id,
                'day_of_week' => null,
                'work_date' => '2026-12-11',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Hadir lengkap (sudah check-in & check-out)
        Attendance::create([
            'employee_id' => $emp1->id,
            'schedule_id' => $childWeekday->id,
            'date' => '2026-12-11',
            'check_in' => '08:25:00',
            'check_out' => '17:00:00',
            'status' => 'hadir',
        ]);
        LeaveRequest::create([
            'employee_id' => $emp2->id,
            'type' => 'cuti',
            'start_date' => '2026-12-11',
            'end_date' => '2026-12-11',
            'reason' => 'Cuti keluarga',
            'status' => 'approved',
        ]);
        // Terlambat (sudah check-in & check-out)
        Attendance::create([
            'employee_id' => $emp3->id,
            'schedule_id' => $shiftPagi->id,
            'date' => '2026-12-11',
            'check_in' => '08:30:00',
            'check_out' => '14:00:00',
            'status' => 'telat',
        ]);
        // Baru check-in (belum check-out, shift masih berjalan pukul 10:00) -> masuk tidak_lengkap, bukan hadir lengkap
        Attendance::create([
            'employee_id' => $emp6->id,
            'schedule_id' => $shiftPagi->id,
            'date' => '2026-12-11',
            'check_in' => '07:55:00',
            'check_out' => null,
            'status' => 'hadir',
        ]);

        Sanctum::actingAs($admin);

        $sumRes = $this->getJson('/api/attendance/status-summary?date=2026-12-11');
        $sumRes->assertOk()->assertJson([
            'success' => true,
            'data' => [
                'semua' => 5,
                'hadir' => 1,
                'terlambat' => 1,
                'tidak_lengkap' => 1,
                'cuti' => 1,
                'belum_hadir' => 1,
                'alpha' => 0,
                'schedule_summary' => [
                    'mode' => 'daily',
                    'total_pegawai_aktif' => 6,
                    'terjadwal' => 5,
                    'cuti_terjadwal' => 1,
                    'bisa_absen' => 4,
                    'libur_atau_tanpa_jadwal' => 1,
                    'schedule_count' => 3,
                ],
            ],
        ]);

        $schedules = collect($sumRes->json('data.schedule_summary.schedules'))->keyBy('schedule_id');
        $this->assertSame(2, $schedules[$childWeekday->id]['scheduled_employees']);
        $this->assertSame(1, $schedules[$childWeekday->id]['checked_in']);
        $this->assertSame(1, $schedules[$childWeekday->id]['cuti']);
        $this->assertSame(2, $schedules[$shiftPagi->id]['scheduled_employees']);
        $this->assertSame(2, $schedules[$shiftPagi->id]['checked_in']);
        $this->assertSame(1, $schedules[$shiftMalam->id]['scheduled_employees']);
        $this->assertSame(1, $schedules[$shiftMalam->id]['belum_hadir']);

        // Filter Hadir Lengkap hanya mengembalikan emp1 (yang sudah check-out), tidak mengikutkan emp6
        $hadirRes = $this->getJson('/api/attendance?date=2026-12-11&status[]=hadir');
        $hadirRes->assertOk()->assertJson(['success' => true]);
        $hadirRows = $hadirRes->json('data');
        $this->assertCount(1, $hadirRows);
        $this->assertSame($emp1->id, $hadirRows[0]['employee_id']);

        // emp6 yang belum check-out masuk ke filter tidak_lengkap dengan flag is_shift_ongoing = true
        $incRes = $this->getJson('/api/attendance?date=2026-12-11&status[]=tidak_lengkap');
        $incRes->assertOk()->assertJson(['success' => true]);
        $incRows = $incRes->json('data');
        $this->assertCount(1, $incRows);
        $this->assertSame($emp6->id, $incRows[0]['employee_id']);
        $this->assertTrue($incRows[0]['is_shift_ongoing']);

        // Filter riwayat tabel berdasarkan Shift Malam -> hanya Pegawai Empat (belum_hadir)
        $malamRes = $this->getJson('/api/attendance?date=2026-12-11&schedule_id='.$shiftMalam->id);
        $malamRes->assertOk()->assertJson(['success' => true]);
        $malamRows = $malamRes->json('data');
        $this->assertCount(1, $malamRows);
        $this->assertSame($emp4->id, $malamRows[0]['employee_id']);
        $this->assertSame('belum_hadir', $malamRows[0]['status']);

        // Filter departemen IGD saja -> 4 aktif, 3 terjadwal, 1 libur, 2 jadwal aktif
        $igdRes = $this->getJson('/api/attendance/status-summary?date=2026-12-11&department_id='.$deptIgd->id);
        $igdRes->assertOk()->assertJsonPath('data.schedule_summary.total_pegawai_aktif', 4)
            ->assertJsonPath('data.schedule_summary.terjadwal', 3)
            ->assertJsonPath('data.schedule_summary.bisa_absen', 3)
            ->assertJsonPath('data.schedule_summary.libur_atau_tanpa_jadwal', 1)
            ->assertJsonPath('data.schedule_summary.schedule_count', 2);
    }

    public function test_status_summary_returns_alpha_leaderboard_scoped_by_account_department_and_pj(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'Asia/Jakarta'));

        $admin = User::factory()->create(['role' => 'admin']);
        $deptIgd = Department::create(['name' => 'IGD Alpha']);
        $deptFarmasi = Department::create(['name' => 'Farmasi Alpha']);

        $pjFarmasi = User::factory()->create([
            'role' => 'pj_bagian',
            'pj_bagian_department_id' => $deptFarmasi->id,
        ]);
        $pjFarmasi->pjDepartments()->attach($deptFarmasi->id);

        $shiftPagi = Schedule::create([
            'name' => 'Pagi Alpha Test',
            'start_time' => '08:00:00',
            'end_time' => '14:00:00',
        ]);

        $empA = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Andi Pratama', 'role' => 'employee'])->id,
            'department_id' => $deptIgd->id,
            'nik_ktp' => '1171000000000001',
            'status' => 'active',
        ]);
        $empB = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Budi Santoso', 'role' => 'employee'])->id,
            'department_id' => $deptFarmasi->id,
            'nik_ktp' => '1171000000000002',
            'status' => 'active',
        ]);
        $empC = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Citra Lestari', 'role' => 'employee'])->id,
            'department_id' => $deptIgd->id,
            'nik_ktp' => '1171000000000003',
            'status' => 'active',
        ]);
        $empD = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Dina Marlina', 'role' => 'employee'])->id,
            'department_id' => $deptFarmasi->id,
            'nik_ktp' => '1171000000000004',
            'status' => 'active',
        ]);

        // Andi (IGD): 3 alpha + 2 hadir + 1 telat
        foreach (['2026-12-01', '2026-12-03', '2026-12-10'] as $d) {
            Attendance::create([
                'employee_id' => $empA->id,
                'schedule_id' => $shiftPagi->id,
                'date' => $d,
                'status' => 'alpha',
            ]);
        }
        foreach (['2026-12-04', '2026-12-05'] as $d) {
            Attendance::create([
                'employee_id' => $empA->id,
                'schedule_id' => $shiftPagi->id,
                'date' => $d,
                'check_in' => '07:55:00',
                'check_out' => '14:05:00',
                'status' => 'hadir',
            ]);
        }
        Attendance::create([
            'employee_id' => $empA->id,
            'schedule_id' => $shiftPagi->id,
            'date' => '2026-12-06',
            'check_in' => '08:40:00',
            'check_out' => '14:05:00',
            'status' => 'telat',
        ]);

        // Budi (Farmasi): 2 alpha + 1 cuti
        foreach (['2026-12-02', '2026-12-10'] as $d) {
            Attendance::create([
                'employee_id' => $empB->id,
                'schedule_id' => $shiftPagi->id,
                'date' => $d,
                'status' => 'alpha',
            ]);
        }
        LeaveRequest::create([
            'employee_id' => $empB->id,
            'type' => 'cuti',
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-07',
            'reason' => 'Keperluan keluarga',
            'status' => 'approved',
        ]);

        // Citra (IGD): 1 alpha
        Attendance::create([
            'employee_id' => $empC->id,
            'schedule_id' => $shiftPagi->id,
            'date' => '2026-12-08',
            'status' => 'alpha',
        ]);

        // Dina (Farmasi): 0 alpha (hadir penuh)
        Attendance::create([
            'employee_id' => $empD->id,
            'schedule_id' => $shiftPagi->id,
            'date' => '2026-12-09',
            'check_in' => '07:50:00',
            'check_out' => '14:02:00',
            'status' => 'hadir',
        ]);

        Sanctum::actingAs($admin);

        // 1. Mode rentang (bulanan) -> peringkat lengkap semua unit
        $rangeRes = $this->getJson('/api/attendance/status-summary?date_from=2026-12-01&date_to=2026-12-10');
        $rangeRes->assertOk()
            ->assertJsonPath('data.alpha', 6)
            ->assertJsonPath('data.alpha_summary.total_alpha', 6)
            ->assertJsonPath('data.alpha_summary.affected_employees', 3)
            ->assertJsonPath('data.alpha_summary.affected_departments', 2);

        $topEmployees = $rangeRes->json('data.alpha_summary.top_employees');
        $this->assertCount(3, $topEmployees);
        $this->assertSame($empA->id, $topEmployees[0]['employee_id']);
        $this->assertSame(3, $topEmployees[0]['alpha_count']);
        $this->assertSame(2, $topEmployees[0]['hadir_count']);
        $this->assertSame(1, $topEmployees[0]['terlambat_count']);
        $this->assertSame($deptIgd->id, $topEmployees[0]['department_id']);
        $this->assertSame(['2026-12-10', '2026-12-03', '2026-12-01'], $topEmployees[0]['alpha_dates']);

        $this->assertSame($empB->id, $topEmployees[1]['employee_id']);
        $this->assertSame(2, $topEmployees[1]['alpha_count']);
        $this->assertSame(1, $topEmployees[1]['cuti_count']);

        $this->assertSame($empC->id, $topEmployees[2]['employee_id']);
        $this->assertSame(1, $topEmployees[2]['alpha_count']);

        $topDepts = $rangeRes->json('data.alpha_summary.top_departments');
        $this->assertCount(2, $topDepts);
        $this->assertSame($deptIgd->id, $topDepts[0]['department_id']);
        $this->assertSame(4, $topDepts[0]['alpha_count']);
        $this->assertSame(2, $topDepts[0]['employee_count']);
        $this->assertSame('Andi Pratama', $topDepts[0]['top_employee_name']);
        $this->assertSame(3, $topDepts[0]['top_employee_alpha']);

        $this->assertSame($deptFarmasi->id, $topDepts[1]['department_id']);
        $this->assertSame(2, $topDepts[1]['alpha_count']);
        $this->assertSame(1, $topDepts[1]['employee_count']);

        // 2. Filter per akun tertentu (search by NIK/name) -> hanya tampil akun terkait
        $searchRes = $this->getJson('/api/attendance/status-summary?date_from=2026-12-01&date_to=2026-12-10&search=Budi');
        $searchRes->assertOk()
            ->assertJsonPath('data.alpha_summary.total_alpha', 2)
            ->assertJsonPath('data.alpha_summary.affected_employees', 1)
            ->assertJsonPath('data.alpha_summary.top_employees.0.employee_id', $empB->id);

        // 3. Mode harian pada 2026-12-10 -> Andi dan Budi masing-masing 1 alpha
        $dailyRes = $this->getJson('/api/attendance/status-summary?date=2026-12-10');
        $dailyRes->assertOk()
            ->assertJsonPath('data.alpha_summary.total_alpha', 2)
            ->assertJsonPath('data.alpha_summary.affected_employees', 2);

        // 4. Role PJ Bagian -> hanya melihat unit bagian yang diawasinya (Farmasi)
        Sanctum::actingAs($pjFarmasi);
        $pjRes = $this->getJson('/api/attendance/status-summary?date_from=2026-12-01&date_to=2026-12-10');
        $pjRes->assertOk()
            ->assertJsonPath('data.alpha_summary.total_alpha', 2)
            ->assertJsonPath('data.alpha_summary.affected_employees', 1)
            ->assertJsonPath('data.alpha_summary.affected_departments', 1)
            ->assertJsonPath('data.alpha_summary.top_employees.0.employee_id', $empB->id)
            ->assertJsonPath('data.alpha_summary.top_departments.0.department_id', $deptFarmasi->id);

        // 5. Mode 1 bulan penuh (Desember) dengan >30 pegawai alpha tidak terpotong di angka 30
        Sanctum::actingAs($admin);
        for ($i = 1; $i <= 32; $i++) {
            $extraEmp = Employee::create([
                'user_id' => User::factory()->create(['name' => sprintf('Pegawai Alpha %02d', $i), 'role' => 'employee'])->id,
                'department_id' => $deptIgd->id,
                'nik_ktp' => sprintf('117100000001%04d', $i),
                'status' => 'active',
            ]);
            Attendance::create([
                'employee_id' => $extraEmp->id,
                'schedule_id' => $shiftPagi->id,
                'date' => '2026-12-02',
                'status' => 'alpha',
            ]);
        }

        $fullMonthRes = $this->getJson('/api/attendance/status-summary?date_from=2026-12-01&date_to=2026-12-31');
        $fullMonthRes->assertOk()
            ->assertJsonPath('data.alpha_summary.total_alpha', 38)
            ->assertJsonPath('data.alpha_summary.affected_employees', 35);
        $this->assertCount(35, $fullMonthRes->json('data.alpha_summary.top_employees'));

        // Pastikan total alpha IGD pada filter "Semua Unit" identik dengan saat difilter unit IGD saja
        $igdAllDeptsEntry = collect($fullMonthRes->json('data.alpha_summary.top_departments'))
            ->firstWhere('department_id', $deptIgd->id);
        $igdOnlyMonthRes = $this->getJson('/api/attendance/status-summary?date_from=2026-12-01&date_to=2026-12-31&department_id=' . $deptIgd->id);
        $igdOnlyMonthRes->assertOk();
        $this->assertSame(
            $igdOnlyMonthRes->json('data.alpha_summary.total_alpha'),
            $igdAllDeptsEntry['alpha_count']
        );
        $this->assertSame(
            $igdOnlyMonthRes->json('data.alpha_summary.top_employees.0.employee_id'),
            $empA->id
        );
    }

    public function test_range_attendance_history_pagination_status_shift_and_multi_month_work(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Range']);
        $dept = Department::create(['name' => 'Rawat Inap Seulanga']);
        $shiftPagi = Schedule::create([
            'name' => 'Pagi',
            'start_time' => '08:00:00',
            'end_time' => '14:00:00',
            'shift_type' => 'normal',
        ]);
        $shiftMalam = Schedule::create([
            'name' => 'Malam',
            'start_time' => '20:00:00',
            'end_time' => '08:00:00',
            'shift_type' => 'normal',
        ]);

        $emp1 = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Alya', 'role' => 'employee'])->id,
            'department_id' => $dept->id,
            'nik_ktp' => 'RNG-001',
            'status' => 'active',
        ]);
        $emp2 = Employee::create([
            'user_id' => User::factory()->create(['name' => 'Bagas', 'role' => 'employee'])->id,
            'department_id' => $dept->id,
            'nik_ktp' => 'RNG-002',
            'status' => 'active',
        ]);

        // Banyak roster work_date historis agar membuktikan query tetap hemat memori dan akurat
        DB::table('employee_schedule')->insert([
            [
                'employee_id' => $emp1->id,
                'schedule_id' => $shiftMalam->id,
                'day_of_week' => null,
                'work_date' => '2026-11-15',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'employee_id' => $emp2->id,
                'schedule_id' => $shiftPagi->id,
                'day_of_week' => 'Senin',
                'work_date' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Hadir lengkap Nov 2026
        Attendance::create([
            'employee_id' => $emp1->id,
            'schedule_id' => $shiftPagi->id,
            'date' => '2026-11-10',
            'check_in' => '07:55:00',
            'check_out' => '14:05:00',
            'status' => 'hadir',
        ]);
        // Hadir tidak lengkap (tanpa check-out) Nov 2026 -> status tampilan tidak_lengkap
        Attendance::create([
            'employee_id' => $emp2->id,
            'schedule_id' => $shiftPagi->id,
            'date' => '2026-11-12',
            'check_in' => '07:58:00',
            'check_out' => null,
            'status' => 'hadir',
        ]);
        // Alpha Des 2026
        Attendance::create([
            'employee_id' => $emp1->id,
            'schedule_id' => $shiftMalam->id,
            'date' => '2026-12-10',
            'status' => 'alpha',
        ]);
        // Cuti lintas hari Nov 2026
        LeaveRequest::create([
            'employee_id' => $emp1->id,
            'type' => 'cuti',
            'start_date' => '2026-11-15',
            'end_date' => '2026-11-16',
            'reason' => 'Izin tahunan',
            'status' => 'approved',
        ]);

        Setting::set('alpha_reconciled_through', '2026-12-31');
        Sanctum::actingAs($admin);

        // 1. Paginasi lintas bulan (1 Nov - 12 Des 2026) -> 4 total rows (3 attendance + 1 leave)
        $p1 = $this->getJson('/api/attendance?date_from=2026-11-01&date_to=2026-12-12&page=1&per_page=2');
        $p1->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.current_page', 1);
        $this->assertCount(2, $p1->json('data'));
        $this->assertSame('2026-12-10', $p1->json('data.0.date'));
        $this->assertSame('leave_period', $p1->json('data.1.row_type'));

        // 2. Filter status tidak_lengkap & hadir (hadir tidak boleh mengikutkan tidak_lengkap)
        $incRes = $this->getJson('/api/attendance?date_from=2026-11-01&date_to=2026-12-12&status[]=tidak_lengkap');
        $incRes->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame('tidak_lengkap', $incRes->json('data.0.display_status'));
        $this->assertSame($emp2->id, $incRes->json('data.0.employee_id'));

        $hadirRes = $this->getJson('/api/attendance?date_from=2026-11-01&date_to=2026-12-12&status[]=hadir');
        $hadirRes->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame($emp1->id, $hadirRes->json('data.0.employee_id'));
        $this->assertSame('2026-11-10', $hadirRes->json('data.0.date'));

        // 3. Filter shift spesifik pada rentang tanggal (Malam -> alpha 10 Des + cuti 15 Nov via roster)
        $shiftRes = $this->getJson('/api/attendance?date_from=2026-11-01&date_to=2026-12-12&schedule_id=' . $shiftMalam->id);
        $shiftRes->assertOk()->assertJsonPath('meta.total', 2);

        // 4. Bulanan November & rentang terbalik/kosong tetap HTTP 200
        $novSummary = $this->getJson('/api/attendance/status-summary?date_from=2026-11-01&date_to=2026-11-30');
        $novSummary->assertOk()
            ->assertJsonPath('data.hadir', 1)
            ->assertJsonPath('data.tidak_lengkap', 1)
            ->assertJsonPath('data.cuti', 1)
            ->assertJsonPath('data.alpha', 0);

        $reversedSummary = $this->getJson('/api/attendance/status-summary?date_from=2026-11-15&date_to=2026-10-12');
        $reversedSummary->assertOk()
            ->assertJsonPath('data.semua', 0)
            ->assertJsonPath('data.alpha_summary.total_alpha', 0);

        $reversedHistory = $this->getJson('/api/attendance?date_from=2026-11-15&date_to=2026-10-12&page=1&per_page=20');
        $reversedHistory->assertOk()->assertJsonPath('meta.total', 0);
    }
}

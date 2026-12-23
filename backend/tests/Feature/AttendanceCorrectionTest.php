<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttendanceCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $pj;

    private User $hr;

    private Employee $emp;

    private Schedule $shift;

    private string $url = '/api/attendance-corrections';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-23 18:00:00'));
        $dept = Department::create(['name' => 'Perawatan']);
        $this->pj = User::factory()->create(['role' => 'pj_bagian', 'pj_bagian_department_id' => $dept->id]);
        $this->staff = User::factory()->create(['role' => 'employee']);
        $this->hr = User::factory()->create(['role' => 'admin']);
        $this->emp = Employee::create(['user_id' => $this->staff->id, 'department_id' => $dept->id,
            'status' => 'active', 'nik_ktp' => '100001']);
        $this->shift = Schedule::create(['name' => 'Pagi', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
        foreach (['Senin', 'Selasa', 'Rabu', 'Minggu'] as $dow) {
            $this->emp->schedules()->attach($this->shift->id, ['day_of_week' => $dow]);
        }
    }

    private function payload(array $changes = []): array
    {
        return $changes + ['work_date' => '2026-12-23', 'schedule_id' => $this->shift->id,
            'check_in' => '08:45', 'check_out' => '16:10', 'reason' => 'Lupa merekam kehadiran',
            'photo' => UploadedFile::fake()->image('bukti.jpg'),
            'photo_out' => UploadedFile::fake()->image('pulang.png')];
    }

    private function review(User $user, string $action = 'approve', array $extra = [])
    {
        $id = AttendanceCorrection::latest('id')->firstOrFail()->id;

        return $this->actingAs($user)->putJson("$this->url/$id/review", $extra + ['action' => $action]);
    }

    public function test_approval_replaces_alpha_preserves_late_minutes_and_waives_only_corrected_deduction(): void
    {
        Setting::set('late_fee_per_minute', '1000');
        $this->emp->attendances()->create(['date' => '2026-12-23', 'status' => 'alpha']);
        $this->actingAs($this->staff)->postJson($this->url, $this->payload())->assertCreated();
        $id = AttendanceCorrection::first()->id;
        $other = User::factory()->create(['role' => 'pj_bagian']);
        $this->actingAs($other)->getJson("$this->url/$id/photo")->assertForbidden();
        $this->actingAs($this->pj)->getJson($this->url)->assertForbidden();
        $this->getJson("$this->url/$id/photo")->assertForbidden();
        $this->getJson("$this->url/count")->assertForbidden();
        $this->review($this->pj)->assertForbidden();
        $this->review($this->staff, 'reject', ['note' => 'Ditolak'])->assertForbidden();
        $this->actingAs($this->hr)->get("$this->url/$id/photo")->assertOk();
        $this->actingAs($this->hr)->getJson("$this->url/count")->assertJsonPath('count', 1);
        $this->assertSame('alpha', Attendance::first()->status);
        $this->review($this->hr)->assertOk();
        $this->review($this->hr)->assertConflict();
        $this->assertSame('telat', Attendance::first()->status);
        $this->assertSame(445, Attendance::first()->duration_minutes);
        $this->emp->attendances()->create(['date' => '2026-12-22', 'status' => 'telat',
            'schedule_id' => $this->shift->id, 'check_in' => '08:30:00', 'check_out' => '16:00:00']);
        $this->getJson('/api/reports/lateness?year=2026&month=12')->assertOk()
            ->assertJsonPath('data.grand_total_late_mins', 75)
            ->assertJsonPath('data.grand_total_deduction', 30000);
    }

    public function test_overnight_shift_and_deadline_follow_actual_end_date(): void
    {
        $this->shift->update(['start_time' => '20:00:00', 'end_time' => '07:00:00']);
        $this->actingAs($this->staff);
        $hours = ['check_in' => '20:00', 'check_out' => '07:00'];
        $this->travelTo(Carbon::parse('2026-12-24 06:59'));
        $this->postJson($this->url, $this->payload($hours))->assertUnprocessable();
        $this->travelTo(Carbon::parse('2026-12-28 00:00'));
        $this->postJson($this->url, $this->payload($hours))->assertUnprocessable();
        $this->travelTo(Carbon::parse('2026-12-27 23:59'));
        $this->postJson($this->url, $this->payload($hours))->assertCreated();
        $this->travelTo(Carbon::parse('2026-12-29'));
        $this->review($this->hr)->assertOk();
        $this->assertSame(660, Attendance::first()->duration_minutes);
    }

    public function test_overnight_quota_belongs_to_shift_start_month_and_only_hr_receives_request(): void
    {
        $this->shift->update(['start_time' => '20:00:00', 'end_time' => '07:00:00']);
        $this->travelTo(Carbon::parse('2026-12-01 07:05'));
        $this->actingAs($this->staff)->postJson($this->url, $this->payload([
            'work_date' => '2026-11-30', 'check_in' => '20:00', 'check_out' => '07:00',
        ]))->assertCreated();
        $this->assertSame(1, $this->hr->notifications()->count());
        $this->assertSame(0, $this->pj->notifications()->count());
        $this->getJson("$this->url/preview?work_date=2026-11-30")->assertJsonPath('used', 1);
        $this->getJson("$this->url/preview?work_date=2026-12-01")->assertJsonPath('used', 0);
        $this->review($this->hr, 'reject')->assertUnprocessable();
        $this->review($this->hr, 'reject', ['note' => 'Foto tidak jelas'])->assertOk();
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->actingAs($this->staff)->getJson("$this->url/preview?work_date=2026-11-30")
            ->assertJsonPath('used', 0)->assertJsonPath('exists', false);
        $this->getJson("$this->url?personal=1")->assertJsonPath('data.0.hr_note', 'Foto tidak jelas');
    }

    public function test_two_missing_times_need_separate_private_photos_for_one_request(): void
    {
        $this->actingAs($this->staff);
        $this->postJson($this->url, $this->payload(['photo_out' => null]))->assertJsonValidationErrors('photo_out');
        $this->postJson($this->url, $this->payload(['photo_out' => UploadedFile::fake()->image('copy.jpg')]))
            ->assertJsonValidationErrors('photo_out');
        $this->postJson($this->url, $this->payload(['photo_out' => UploadedFile::fake()->image('large.png')->size(5121)]))
            ->assertJsonValidationErrors('photo_out');
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('attendance_corrections', 0);

        $this->postJson($this->url, $this->payload())->assertCreated();
        $id = AttendanceCorrection::firstOrFail()->id;
        $this->getJson("$this->url?personal=1")->assertJsonPath('data.0.has_second_photo', true)
            ->assertJsonMissingPath('data.0.second_photo_path')->assertJsonMissingPath('data.0.photo_path');
        $this->getJson("$this->url/preview?work_date=2026-12-23")->assertJsonPath('used', 1);
        $this->get("$this->url/$id/photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get("$this->url/$id/photo?second=1")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->pj)->getJson("$this->url/$id/photo?second=1")->assertForbidden();
        $this->actingAs($this->hr)->get("$this->url/$id/photo?second=1")->assertOk();

        // Earlier submissions can have two missing times and a single shared proof.
        AttendanceCorrection::firstOrFail()->update(['second_photo_path' => null]);
        $this->getJson($this->url)->assertJsonPath('data.0.has_second_photo', false);
        $this->get("$this->url/$id/photo")->assertOk();
        $this->getJson("$this->url/$id/photo?second=1")->assertNotFound();
    }

    public function test_proof_times_duplicate_and_monthly_limit(): void
    {
        $this->actingAs($this->staff);
        $this->postJson($this->url, $this->payload(['photo' => null]))->assertUnprocessable();
        $this->postJson($this->url, $this->payload(['check_out' => '19:00']))->assertUnprocessable();
        $this->postJson($this->url, $this->payload(['check_in' => '17:00']))->assertUnprocessable();
        $this->postJson($this->url, $this->payload())->assertCreated();
        $this->postJson($this->url, $this->payload())->assertUnprocessable();
        foreach ([22, 21] as $day) {
            $this->postJson($this->url, $this->payload(['work_date' => "2026-12-$day"]))->assertCreated();
        }
        $this->getJson("$this->url/preview?work_date=2026-12-20")->assertJsonPath('used', 3);
        $this->postJson($this->url, $this->payload(['work_date' => '2026-12-20']))->assertUnprocessable();
        $this->assertCount(6, Storage::disk('local')->allFiles());
        $this->review($this->hr, 'reject', ['note' => 'Bukti kurang jelas'])->assertOk();
        $this->actingAs($this->staff)->postJson($this->url, $this->payload(['work_date' => '2026-12-20']))->assertCreated();
        $this->assertDatabaseCount('attendance', 0);
    }

    public function test_pj_goes_directly_to_super_admin_and_existing_time_is_protected(): void
    {
        $this->emp->update(['user_id' => $this->pj->id]);
        $this->emp->attendances()->create(['date' => '2026-12-23', 'status' => 'hadir', 'check_in' => '08:01:12']);
        $this->actingAs($this->pj)->postJson($this->url, $this->payload())->assertUnprocessable();
        $this->postJson($this->url, $this->payload(['check_in' => null, 'photo_out' => null]))->assertCreated();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame('pending_hr', AttendanceCorrection::first()->status);
        $this->review($this->pj)->assertForbidden();
        $this->review(User::factory()->create(['role' => 'super_admin']), 'approve', ['check_out' => '16:15'])->assertOk();
        $this->assertSame('08:01:12', Attendance::first()->check_in);
        $this->assertSame('16:15:00', Attendance::first()->check_out);
    }

    public function test_shift_end_and_checkout_only_record(): void
    {
        $this->emp->attendances()->create(['date' => '2026-12-23', 'status' => 'alpha', 'check_out' => '16:00:00']);
        $this->actingAs($this->staff);
        $this->travelTo(Carbon::parse('2026-12-23 15:59:59'));
        $this->postJson($this->url, $this->payload(['check_out' => null, 'photo_out' => null]))->assertUnprocessable();
        $this->travelTo(Carbon::parse('2026-12-23 16:00:00'));
        $this->postJson($this->url, $this->payload(['check_out' => null, 'photo_out' => null]))->assertCreated();
        $this->getJson("$this->url?personal=1")->assertJsonPath('data.0.status', 'pending_hr')
            ->assertJsonMissingPath('data.0.photo_path');
        $this->review($this->hr, 'approve', ['check_in' => '08:01'])->assertOk();
        $this->assertSame('08:01:00', Attendance::first()->check_in);
        $this->assertSame('16:00:00', Attendance::first()->check_out);
        $this->assertSame('hadir', Attendance::first()->status);
        $this->assertSame('08:45:00', AttendanceCorrection::first()->requested_in);
    }

    public function test_holiday_and_complete_or_excused_attendance_do_not_accept_corrections(): void
    {
        $this->actingAs($this->staff);
        Holiday::create(['date' => '2026-12-23', 'name' => 'Libur Uji']);
        $this->postJson($this->url, $this->payload())->assertUnprocessable();
        $this->emp->attendances()->create(['date' => '2026-12-22', 'status' => 'cuti']);
        $this->postJson($this->url, $this->payload(['work_date' => '2026-12-22']))->assertUnprocessable();
        $this->emp->attendances()->create(['date' => '2026-12-21', 'status' => 'hadir',
            'check_in' => '08:00:00', 'check_out' => '16:01:00']);
        $this->postJson($this->url, $this->payload(['work_date' => '2026-12-21']))->assertUnprocessable();
        $this->assertDatabaseCount('attendance_corrections', 0);
    }

    public function test_pivot_supervisor_and_changed_schedule_are_checked(): void
    {
        $this->pj->update(['pj_bagian_department_id' => null]);
        $this->pj->pjDepartments()->attach($this->emp->department_id);
        $this->actingAs($this->staff)->postJson($this->url, $this->payload())->assertCreated();
        $this->review($this->pj)->assertForbidden();
        $this->shift->update(['end_time' => '17:00:00']);
        $this->review($this->hr)->assertUnprocessable();
        $this->assertDatabaseCount('attendance', 0);
    }

    public function test_changed_attendance_cannot_be_overwritten(): void
    {
        $this->actingAs($this->staff)->postJson($this->url, $this->payload())->assertCreated();
        $this->emp->attendances()->create(['date' => '2026-12-23', 'status' => 'hadir', 'check_in' => '08:02:00']);
        $this->review($this->hr)->assertUnprocessable();
        $this->assertNull(Attendance::first()->check_out);
    }
}

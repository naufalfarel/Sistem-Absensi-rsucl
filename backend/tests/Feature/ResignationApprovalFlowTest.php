<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\ResignationRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResignationApprovalFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_staff_resignation_routes_to_pj_bagian_and_admin_can_approve_before_pj_confirms(): void
    {
        Storage::fake('public');
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'Asia/Jakarta'));

        $farmasi = Department::create(['name' => 'Farmasi / Poli Rawat Jalan']);
        $otherDept = Department::create(['name' => 'IGD']);

        $admin = User::factory()->create(['role' => 'admin']);
        $pjFarmasi = User::factory()->create([
            'name' => 'PJ Farmasi',
            'role' => 'pj_bagian',
            'pj_bagian_department_id' => $farmasi->id,
        ]);
        $pjFarmasi->pjDepartments()->attach($farmasi->id);

        $pjIgd = User::factory()->create([
            'name' => 'PJ IGD',
            'role' => 'pj_bagian',
            'pj_bagian_department_id' => $otherDept->id,
        ]);
        $pjIgd->pjDepartments()->attach($otherDept->id);

        $staffUser = User::factory()->create(['name' => 'Irma Suryani, A.Md.Far', 'role' => 'employee']);
        Employee::create([
            'user_id' => $staffUser->id,
            'department_id' => $farmasi->id,
            'nik_ktp' => '1171010101010099',
            'status' => 'active',
        ]);

        // 1. Pegawai mengajukan resign pada 2 Des 2026 dengan tanggal efektif 1 Jan 2027
        Sanctum::actingAs($staffUser);
        $submitRes = $this->postJson('/api/resignation-requests', [
            'effective_date' => '2027-01-01',
            'reason' => 'Ingin mengembangkan karir di lingkungan baru.',
            'attachment' => UploadedFile::fake()->create('surat_resign.pdf', 120, 'application/pdf'),
        ]);

        $submitRes->assertCreated()
            ->assertJsonPath('data.pj_status', 'pending')
            ->assertJsonPath('data.status', 'pending');

        $resignationId = $submitRes->json('data.id');

        // PJ Farmasi menerima notifikasi staf baru, sedangkan PJ IGD tidak menerima
        $this->assertDatabaseHas('notifications', [
            'user_id' => $pjFarmasi->id,
            'type' => 'resignation',
            'title' => 'Pengajuan Resign Baru Staf',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $pjIgd->id,
            'type' => 'resignation',
        ]);

        // 2. PJ Farmasi melihat pengajuan 2027 di daftar, sedangkan PJ IGD tidak
        Sanctum::actingAs($pjFarmasi);
        $this->getJson('/api/resignation-requests?per_page=100')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $resignationId);

        Sanctum::actingAs($pjIgd);
        $this->getJson('/api/resignation-requests?per_page=100')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // 3. Admin tetap dapat langsung menyetujui walaupun PJ Bagian belum mengonfirmasi
        Sanctum::actingAs($admin);
        $adminApproveRes = $this->putJson("/api/resignation-requests/{$resignationId}/review", [
            'status' => 'approved',
        ]);

        $adminApproveRes->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.pj_status', 'approved')
            ->assertJsonPath('data.pj_note', 'Disetujui langsung oleh Admin');

        $this->assertDatabaseHas('resignation_requests', [
            'id' => $resignationId,
            'status' => 'approved',
            'pj_status' => 'approved',
            'reviewed_by' => $admin->id,
        ]);
    }

    public function test_pj_confirmation_proceeds_to_admin_and_fallback_legacy_pj_department_receives_notification(): void
    {
        Storage::fake('public');
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'Asia/Jakarta'));

        $unit = Department::create(['name' => 'Laboratorium']);
        $admin = User::factory()->create(['role' => 'admin']);

        // PJ hanya memiliki kolom legacy pj_bagian_department_id tanpa row pivot pj_departments
        $legacyPj = User::factory()->create([
            'name' => 'PJ Legacy Lab',
            'role' => 'pj_bagian',
            'pj_bagian_department_id' => $unit->id,
        ]);

        $staffUser = User::factory()->create(['name' => 'Staf Lab', 'role' => 'employee']);
        Employee::create([
            'user_id' => $staffUser->id,
            'department_id' => $unit->id,
            'nik_ktp' => '1171010101010100',
            'status' => 'active',
        ]);

        Sanctum::actingAs($staffUser);
        $submitRes = $this->postJson('/api/resignation-requests', [
            'effective_date' => '2027-01-05',
            'reason' => 'Melanjutkan pendidikan profesi spesialis.',
            'attachment' => UploadedFile::fake()->create('resign_lab.pdf', 120, 'application/pdf'),
        ]);

        $submitRes->assertCreated()->assertJsonPath('data.pj_status', 'pending');
        $resignationId = $submitRes->json('data.id');

        // PJ mengonfirmasi (Setuju) -> status utama tetap pending menunggu Admin
        Sanctum::actingAs($legacyPj);
        $this->putJson("/api/resignation-requests/{$resignationId}/pj-review", [
            'status' => 'approved',
            'pj_note' => 'Sudah diserahterimakan di unit.',
        ])->assertOk()
          ->assertJsonPath('data.pj_status', 'approved')
          ->assertJsonPath('data.status', 'pending');

        // Admin menyetujui final
        Sanctum::actingAs($admin);
        $this->putJson("/api/resignation-requests/{$resignationId}/review", [
            'status' => 'approved',
            'admin_note' => 'Disetujui HRD.',
        ])->assertOk()
          ->assertJsonPath('data.status', 'approved')
          ->assertJsonPath('data.pj_status', 'approved')
          ->assertJsonPath('data.pj_note', 'Sudah diserahterimakan di unit.');
    }

    public function test_admin_direct_reject_while_pj_pending_uses_rejection_fallback_note(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'Asia/Jakarta'));

        $unit = Department::create(['name' => 'Radiologi']);
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = Employee::create([
            'user_id' => User::factory()->create(['role' => 'employee'])->id,
            'department_id' => $unit->id,
            'nik_ktp' => '1171010101010101',
            'status' => 'active',
        ]);

        $resignation = ResignationRequest::create([
            'employee_id' => $staff->id,
            'request_date' => '2026-12-02',
            'effective_date' => '2027-01-02',
            'notice_days' => 31,
            'reason' => 'Keperluan keluarga.',
            'status' => 'pending',
            'pj_status' => 'pending',
        ]);

        Sanctum::actingAs($admin);
        $this->putJson("/api/resignation-requests/{$resignation->id}/review", [
            'status' => 'rejected',
        ])->assertOk()
          ->assertJsonPath('data.status', 'rejected')
          ->assertJsonPath('data.pj_status', 'rejected')
          ->assertJsonPath('data.pj_note', 'Ditolak langsung oleh Admin');
    }

    public function test_account_remains_active_during_notice_period_and_cannot_be_deactivated_before_effective_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));

        $unit = Department::create(['name' => 'Farmasi']);
        $admin = User::factory()->create(['role' => 'admin']);
        $staffUser = User::factory()->create([
            'name' => 'Irma Suryani',
            'username' => 'irma.suryani',
            'role' => 'employee',
        ]);
        $staff = Employee::create([
            'user_id' => $staffUser->id,
            'department_id' => $unit->id,
            'nik_ktp' => '1171010101010102',
            'status' => 'active',
        ]);

        $resignation = ResignationRequest::create([
            'employee_id' => $staff->id,
            'request_date' => '2026-12-02',
            'effective_date' => '2027-01-01',
            'notice_days' => 30,
            'reason' => 'Ingin mengembangkan karir.',
            'status' => 'pending',
            'pj_status' => 'pending',
        ]);

        Sanctum::actingAs($admin);

        // Admin langsung menyetujui pada 7 Des 2026 (masih sisa 25 hari menuju 1 Jan 2027)
        $this->putJson("/api/resignation-requests/{$resignation->id}/review", [
            'status' => 'approved',
        ])->assertOk()
          ->assertJsonPath('data.status', 'approved');

        // Selama belum masuk tanggal efektif, akun wajib tetap aktif
        $this->assertDatabaseHas('employees', [
            'id' => $staff->id,
            'status' => 'active',
        ]);

        // Tombol / API nonaktifkan akun ditolak sebelum 1 Jan 2027
        $this->putJson("/api/resignation-requests/{$resignation->id}/deactivate-account")
            ->assertUnprocessable();

        $this->assertDatabaseHas('employees', [
            'id' => $staff->id,
            'status' => 'active',
        ]);

        // Scheduler pada 31 Des 2026 tidak menonaktifkan akun yang baru efektif 1 Jan 2027
        Carbon::setTestNow(Carbon::parse('2026-12-31 23:50:00', 'Asia/Jakarta'));
        $this->artisan('resignations:deactivate-due')->assertSuccessful();
        $this->assertDatabaseHas('employees', [
            'id' => $staff->id,
            'status' => 'active',
        ]);
    }

    public function test_approved_account_auto_deactivates_on_effective_date_via_command_and_auth(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));

        $unit = Department::create(['name' => 'Gizi']);
        $pjUser = User::factory()->create([
            'name' => 'PJ Gizi Resign',
            'username' => 'pj.gizi',
            'role' => 'pj_bagian',
            'pj_bagian_department_id' => $unit->id,
        ]);
        $pjUser->pjDepartments()->attach($unit->id);

        $pjEmployee = Employee::create([
            'user_id' => $pjUser->id,
            'department_id' => $unit->id,
            'nik_ktp' => '1171010101010103',
            'status' => 'active',
        ]);

        $staffUser = User::factory()->create([
            'name' => 'Staf Gizi',
            'username' => 'staf.gizi',
            'role' => 'employee',
        ]);
        $staffEmployee = Employee::create([
            'user_id' => $staffUser->id,
            'department_id' => $unit->id,
            'nik_ktp' => '1171010101010104',
            'status' => 'active',
        ]);

        ResignationRequest::create([
            'employee_id' => $pjEmployee->id,
            'request_date' => '2026-12-02',
            'effective_date' => '2027-01-01',
            'notice_days' => 30,
            'reason' => 'Pindah domisili keluar kota.',
            'status' => 'approved',
            'pj_status' => 'approved',
        ]);

        ResignationRequest::create([
            'employee_id' => $staffEmployee->id,
            'request_date' => '2026-12-02',
            'effective_date' => '2027-01-01',
            'notice_days' => 30,
            'reason' => 'Melanjutkan studi penuh waktu.',
            'status' => 'approved',
            'pj_status' => 'approved',
        ]);

        $pjToken = $pjUser->createToken('web')->plainTextToken;
        $staffToken = $staffUser->createToken('web')->plainTextToken;

        // Sebelum tanggal efektif, token /api/me masih bisa diakses
        $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->getJson('/api/me')
            ->assertOk();

        // Masuk tanggal efektif 1 Jan 2027 -> command menonaktifkan PJ, dan /api/me otomatis menonaktifkan Staf walau cron belum jalan
        Carbon::setTestNow(Carbon::parse('2027-01-01 00:05:00', 'Asia/Jakarta'));
        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->getJson('/api/me')
            ->assertForbidden();

        $this->assertDatabaseHas('employees', [
            'id' => $staffEmployee->id,
            'status' => 'inactive',
        ]);
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $staffUser->id,
            'tokenable_type' => User::class,
        ]);

        // Jalankan command untuk menonaktifkan PJ Gizi yang sudah jatuh tempo
        $this->artisan('resignations:deactivate-due')->assertSuccessful();

        $this->assertDatabaseHas('employees', [
            'id' => $pjEmployee->id,
            'status' => 'inactive',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $pjUser->id,
            'role' => 'employee',
            'pj_bagian_department_id' => null,
        ]);
        $this->assertDatabaseMissing('pj_departments', [
            'user_id' => $pjUser->id,
        ]);
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $pjUser->id,
            'tokenable_type' => User::class,
        ]);

        // Token lama (401 karena sudah dicabut) & login baru terblokir (403)
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$pjToken}")
            ->getJson('/api/me')
            ->assertUnauthorized();

        $this->postJson('/api/login', [
            'username' => 'pj.gizi',
            'password' => '123456',
        ])->assertForbidden();
    }

    public function test_pending_resignation_does_not_auto_deactivate_even_after_effective_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'Asia/Jakarta'));

        $unit = Department::create(['name' => 'Rekam Medis']);
        $staff = Employee::create([
            'user_id' => User::factory()->create(['role' => 'employee'])->id,
            'department_id' => $unit->id,
            'nik_ktp' => '1171010101010105',
            'status' => 'active',
        ]);

        ResignationRequest::create([
            'employee_id' => $staff->id,
            'request_date' => '2026-12-01',
            'effective_date' => '2027-01-01',
            'notice_days' => 31,
            'reason' => 'Belum disetujui oleh Admin.',
            'status' => 'pending',
            'pj_status' => 'approved',
        ]);

        $this->artisan('resignations:deactivate-due')->assertSuccessful();

        $this->assertDatabaseHas('employees', [
            'id' => $staff->id,
            'status' => 'active',
        ]);
    }

    public function test_admin_and_super_admin_can_edit_resignation_dates_and_non_admins_are_forbidden(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00:00', 'Asia/Jakarta'));

        $unit = Department::create(['name' => 'Radiologi']);
        $admin = User::factory()->create(['name' => 'Admin HRD', 'role' => 'admin']);
        $superAdmin = User::factory()->create(['name' => 'Direktur Super', 'role' => 'super_admin']);
        $pjUser = User::factory()->create(['role' => 'pj_bagian', 'pj_bagian_department_id' => $unit->id]);
        $pjUser->pjDepartments()->attach($unit->id);

        $staffUser = User::factory()->create(['name' => 'Pegawai Salah Input', 'role' => 'employee']);
        $staffEmp = Employee::create([
            'user_id' => $staffUser->id,
            'department_id' => $unit->id,
            'nik_ktp' => '1171010101010201',
            'status' => 'active',
        ]);

        $resignation = ResignationRequest::create([
            'employee_id' => $staffEmp->id,
            'request_date' => '2026-12-10',
            'effective_date' => '2027-02-15',
            'notice_days' => 67,
            'reason' => 'Ingin mengedit tanggal karena salah ketik bulan efektif.',
            'status' => 'pending',
            'pj_status' => 'pending',
        ]);

        // Employee & PJ Bagian dilarang mengubah tanggal pengunduran diri
        Sanctum::actingAs($staffUser);
        $this->putJson("/api/resignation-requests/{$resignation->id}/dates", [
            'effective_date' => '2027-01-20',
        ])->assertForbidden();

        Sanctum::actingAs($pjUser);
        $this->putJson("/api/resignation-requests/{$resignation->id}/dates", [
            'effective_date' => '2027-01-20',
        ])->assertForbidden();

        // Admin dapat mengubah tanggal efektif walau < 30 hari pada pengajuan pending
        Sanctum::actingAs($admin);
        $adminEdit = $this->putJson("/api/resignation-requests/{$resignation->id}/dates", [
            'request_date' => '2026-12-12',
            'effective_date' => '2026-12-25',
        ]);
        $adminEdit->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.notice_days', 13);

        $this->assertSame('2026-12-12', $resignation->fresh()->request_date->toDateString());
        $this->assertSame('2026-12-25', $resignation->fresh()->effective_date->toDateString());
        $this->assertDatabaseHas('notifications', [
            'user_id' => $staffUser->id,
            'type' => 'resignation',
            'title' => 'Tanggal Pengunduran Diri Diperbarui',
        ]);

        // Setujui pengajuan (efektif masih di masa depan 25 Des -> akun masih aktif)
        $this->putJson("/api/resignation-requests/{$resignation->id}/review", [
            'status' => 'approved',
        ])->assertOk();
        $this->assertDatabaseHas('employees', ['id' => $staffEmp->id, 'status' => 'active']);

        // Super Admin memundurkan tanggal efektif ke hari ini (13 Des 2026) -> otomatis menonaktifkan akun
        Sanctum::actingAs($superAdmin);
        $this->putJson("/api/resignation-requests/{$resignation->id}/dates", [
            'effective_date' => '2026-12-13',
        ])->assertOk()->assertJsonPath('data.notice_days', 1);

        $this->assertDatabaseHas('employees', ['id' => $staffEmp->id, 'status' => 'inactive']);

        // Super Admin mengoreksi kembali tanggal efektif ke masa depan (15 Jan 2027) -> akun aktif lagi hingga jatuh tempo
        $this->putJson("/api/resignation-requests/{$resignation->id}/dates", [
            'effective_date' => '2027-01-15',
        ])->assertOk()->assertJsonPath('data.notice_days', 34);

        $this->assertDatabaseHas('employees', ['id' => $staffEmp->id, 'status' => 'active']);
    }
}

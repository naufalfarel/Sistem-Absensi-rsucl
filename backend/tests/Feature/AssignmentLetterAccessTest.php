<?php

namespace Tests\Feature;

use App\Models\AssignmentLetter;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssignmentLetterAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_list_assignable_users_including_admins_pj_and_active_employees(): void
    {
        $dept = Department::create(['name' => 'Keperawatan']);
        $pos = Position::create(['name' => 'Perawat']);

        $superAdmin = User::factory()->create(['name' => 'Direktur Super', 'role' => 'super_admin']);
        $admin = User::factory()->create(['name' => 'Admin HRD', 'role' => 'admin']);
        $pj = User::factory()->create([
            'name' => 'PJ Ruangan',
            'role' => 'pj_bagian',
            'pj_bagian_department_id' => $dept->id,
        ]);
        Employee::create([
            'user_id' => $pj->id,
            'department_id' => $dept->id,
            'position_id' => $pos->id,
            'nik_ktp' => '1171010101010001',
            'status' => 'active',
        ]);

        $activeStaff = User::factory()->create(['name' => 'Pegawai Aktif', 'role' => 'employee']);
        Employee::create([
            'user_id' => $activeStaff->id,
            'department_id' => $dept->id,
            'position_id' => $pos->id,
            'nik_ktp' => '1171010101010002',
            'status' => 'active',
        ]);

        $inactiveStaff = User::factory()->create(['name' => 'Pegawai Nonaktif', 'role' => 'employee']);
        Employee::create([
            'user_id' => $inactiveStaff->id,
            'department_id' => $dept->id,
            'position_id' => $pos->id,
            'nik_ktp' => '1171010101010003',
            'status' => 'inactive',
        ]);

        // Non-admin ditolak
        Sanctum::actingAs($activeStaff);
        $this->getJson('/api/assignment-letters/assignable-users')->assertForbidden();

        // Admin mendapatkan semua user aktif (admin, super_admin, pj_bagian, employee)
        Sanctum::actingAs($admin);
        $res = $this->getJson('/api/assignment-letters/assignable-users')->assertOk();

        $userIds = collect($res->json('data'))->pluck('user_id')->all();
        $this->assertContains($superAdmin->id, $userIds);
        $this->assertContains($admin->id, $userIds);
        $this->assertContains($pj->id, $userIds);
        $this->assertContains($activeStaff->id, $userIds);
        $this->assertNotContains($inactiveStaff->id, $userIds);
    }

    public function test_multi_user_assignment_filters_by_assigned_user_id_and_blocks_unassigned_users(): void
    {
        $dept = Department::create(['name' => 'Farmasi']);
        $pos = Position::create(['name' => 'Apoteker']);

        $creatorAdmin = User::factory()->create(['name' => 'Admin Pembuat', 'role' => 'admin']);
        $assignedAdmin = User::factory()->create(['name' => 'Admin Ditugaskan', 'role' => 'admin']);

        $staffUser1 = User::factory()->create(['name' => 'Pegawai Satu', 'role' => 'employee']);
        $emp1 = Employee::create([
            'user_id' => $staffUser1->id,
            'department_id' => $dept->id,
            'position_id' => $pos->id,
            'nik_ktp' => '1171010101010011',
            'status' => 'active',
        ]);

        $staffUser2 = User::factory()->create(['name' => 'Pegawai Dua', 'role' => 'employee']);
        $emp2 = Employee::create([
            'user_id' => $staffUser2->id,
            'department_id' => $dept->id,
            'position_id' => $pos->id,
            'nik_ktp' => '1171010101010012',
            'status' => 'active',
        ]);

        $unassignedUser = User::factory()->create(['name' => 'Pegawai Tidak Ditugaskan', 'role' => 'employee']);
        Employee::create([
            'user_id' => $unassignedUser->id,
            'department_id' => $dept->id,
            'position_id' => $pos->id,
            'nik_ktp' => '1171010101010013',
            'status' => 'active',
        ]);

        Sanctum::actingAs($creatorAdmin);
        $createRes = $this->postJson('/api/assignment-letters/admin-create', [
            'user_id' => $staffUser1->id,
            'employee_id' => $emp1->id,
            'director_type' => 'rs_director',
            'letter_number_seq' => 7,
            'letter_date' => '2026-12-07',
            'title' => 'Rapat Koordinasi Akreditasi RS',
            'travel_purpose' => 'Menghadiri rapat koordinasi akreditasi',
            'travel_date' => 'Senin/ 07 Desember 2026',
            'travel_time' => '09.00 WIB s.d selesai',
            'travel_place' => 'Dinas Kesehatan Aceh',
            'assigned_employees' => [
                [
                    'user_id' => $staffUser1->id,
                    'employee_id' => $emp1->id,
                    'name' => $staffUser1->name,
                    'unit_kerja' => 'Farmasi',
                    'jabatan' => 'Apoteker',
                ],
                [
                    'user_id' => $staffUser2->id,
                    'employee_id' => $emp2->id,
                    'name' => $staffUser2->name,
                    'unit_kerja' => 'Farmasi',
                    'jabatan' => 'Apoteker',
                ],
                [
                    'user_id' => $assignedAdmin->id,
                    'employee_id' => null,
                    'name' => $assignedAdmin->name,
                    'unit_kerja' => 'Administrator / HRD',
                    'jabatan' => 'Administrator',
                ],
            ],
        ])->assertCreated();

        $letterId = $createRes->json('data.id');

        // Filter admin berdasarkan user_id yang ditugaskan vs tidak ditugaskan
        $this->getJson('/api/assignment-letters?user_id=' . $assignedAdmin->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $letterId);

        $this->getJson('/api/assignment-letters?user_id=' . $unassignedUser->id)
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Setiap user yang ditugaskan melihat surat di akun masing-masing
        foreach ([$staffUser1, $staffUser2, $assignedAdmin] as $targetUser) {
            Sanctum::actingAs($targetUser);
            $this->getJson('/api/assignment-letters?personal=1')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $letterId);

            $this->getJson("/api/assignment-letters/{$letterId}")
                ->assertOk()
                ->assertJsonPath('data.id', $letterId);

            $downloadRes = $this->get("/api/assignment-letters/{$letterId}/download");
            $downloadRes->assertOk();
            $this->assertStringContainsString('Menghadiri rapat koordinasi akreditasi', $downloadRes->getContent());
            $this->assertStringContainsString('007/STU/DIR/RSUCL/XII/2026', $downloadRes->getContent());
        }

        // User pembuat tidak ditugaskan -> mode personal admin harus kosong
        Sanctum::actingAs($creatorAdmin);
        $this->getJson('/api/assignment-letters?personal=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // User lain yang tidak ditugaskan tidak dapat melihat, mengunduh, atau mengunggah laporan
        Sanctum::actingAs($unassignedUser);
        $this->getJson('/api/assignment-letters')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson("/api/assignment-letters/{$letterId}")->assertForbidden();
        $this->getJson("/api/assignment-letters/{$letterId}/download")->assertForbidden();

        Storage::fake('public');
        $this->post("/api/assignment-letters/{$letterId}/upload-report", [
            'attendance_proof' => UploadedFile::fake()->image('bukti.jpg'),
            'activity_notes' => 'Tidak sah',
        ], ['Accept' => 'application/json'])->assertForbidden();

        // User ditugaskan ke-2 dapat mengunggah laporan kegiatan
        Sanctum::actingAs($staffUser2);
        $this->post("/api/assignment-letters/{$letterId}/upload-report", [
            'attendance_proof' => UploadedFile::fake()->image('bukti_staf2.jpg'),
            'activity_notes' => 'Rapat koordinasi berjalan lancar.',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.activity_notes', 'Rapat koordinasi berjalan lancar.');
    }

    public function test_admin_only_assignment_without_employee_profile_supports_view_download_and_report_upload(): void
    {
        Storage::fake('public');

        $creatorAdmin = User::factory()->create(['name' => 'Super Admin Pembuat', 'role' => 'super_admin']);
        $targetAdmin = User::factory()->create(['name' => 'Admin Target Tugas', 'role' => 'admin']);

        Sanctum::actingAs($creatorAdmin);
        $pdfAttachment = UploadedFile::fake()->create('surat_resmi.pdf', 150, 'application/pdf');

        $res = $this->post('/api/assignment-letters/admin-create', [
            'user_id' => $targetAdmin->id,
            'director_type' => 'pt_director',
            'letter_number_seq' => 12,
            'letter_date' => '2026-12-08',
            'title' => 'Audit Manajemen Mutu Internal',
            'travel_purpose' => 'Pelaksanaan audit internal PT',
            'travel_date' => 'Selasa/ 08 Desember 2026',
            'travel_time' => '10.00 WIB s.d selesai',
            'travel_place' => 'Kantor Pusat PT CLU',
            'assigned_employees' => [
                [
                    'user_id' => $targetAdmin->id,
                    'name' => $targetAdmin->name,
                    'unit_kerja' => 'Administrator / HRD',
                    'jabatan' => 'Administrator',
                ],
            ],
            'document' => $pdfAttachment,
        ], ['Accept' => 'application/json']);

        $res->assertCreated()
            ->assertJsonPath('data.employee_id', null)
            ->assertJsonPath('data.user_id', $targetAdmin->id);

        $letterId = $res->json('data.id');
        $letter = AssignmentLetter::findOrFail($letterId);
        $this->assertNull($letter->employee_id);
        $this->assertSame($targetAdmin->id, $letter->user_id);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $targetAdmin->id,
            'type' => 'assignment_letter',
        ]);

        // Admin target melihat di daftar personalnya, mengunduh PDF lampiran, lalu upload laporan
        Sanctum::actingAs($targetAdmin);
        $this->getJson('/api/assignment-letters?personal=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $letterId);

        $this->getJson("/api/assignment-letters/{$letterId}")
            ->assertOk()
            ->assertJsonPath('data.user.name', $targetAdmin->name);

        $downloadRes = $this->get("/api/assignment-letters/{$letterId}/download");
        $downloadRes->assertOk();
        $this->assertStringContainsString('attachment', (string) $downloadRes->headers->get('content-disposition'));

        // Upload laporan pertama (dengan file bukti)
        $this->post("/api/assignment-letters/{$letterId}/upload-report", [
            'attendance_proof' => UploadedFile::fake()->image('foto_audit.png'),
            'activity_notes' => 'Audit selesai dilaksanakan sesuai jadwal.',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        // Edit catatan laporan tanpa upload ulang foto
        $this->post("/api/assignment-letters/{$letterId}/upload-report", [
            'activity_notes' => 'Audit selesai dan berita acara telah ditandatangani.',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.activity_notes', 'Audit selesai dan berita acara telah ditandatangani.');
    }
}

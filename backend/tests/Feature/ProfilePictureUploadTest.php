<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use App\Models\User;
use App\Support\ProfilePictureStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfilePictureUploadTest extends TestCase
{
    use RefreshDatabase;

    private function tinyPngBase64(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    }

    public function test_employee_can_upload_replace_and_remove_profile_picture_under_2mb(): void
    {
        Storage::fake('public');

        $dept = Department::create(['name' => 'Keperawatan']);
        $pos = Position::create(['name' => 'Perawat']);
        $user = User::factory()->create(['role' => 'employee']);
        Employee::create([
            'user_id' => $user->id,
            'department_id' => $dept->id,
            'position_id' => $pos->id,
            'nik_ktp' => '1171010101010101',
            'status' => 'active',
        ]);

        Sanctum::actingAs($user);

        // 1. Upload foto pertama (JPEG Base64 < 2 MB)
        $firstPayload = 'data:image/jpeg;base64,' . base64_encode(str_repeat('A', 64 * 1024));
        $firstRes = $this->putJson('/api/profile', [
            'profile_picture' => $firstPayload,
        ])->assertOk();

        $user->refresh();
        $firstStoredPath = $user->profile_picture;
        $this->assertNotNull($firstStoredPath);
        $this->assertStringStartsWith('/storage/profiles/profile_' . $user->id . '_', $firstStoredPath);
        Storage::disk('public')->assertExists(ltrim(str_replace('/storage/', '', $firstStoredPath), '/'));
        $this->assertStringContainsString('/storage/profiles/', $firstRes->json('data.profile_picture'));

        // 2. Ganti dengan foto kedua (PNG Base64 < 2 MB) -> foto lama terhapus
        $secondRes = $this->putJson('/api/profile', [
            'profile_picture' => $this->tinyPngBase64(),
        ])->assertOk();

        $user->refresh();
        $secondStoredPath = $user->profile_picture;
        $this->assertNotSame($firstStoredPath, $secondStoredPath);
        Storage::disk('public')->assertMissing(ltrim(str_replace('/storage/', '', $firstStoredPath), '/'));
        Storage::disk('public')->assertExists(ltrim(str_replace('/storage/', '', $secondStoredPath), '/'));
        $this->assertStringContainsString('.png', $secondRes->json('data.profile_picture'));

        // 3. Hapus foto profil (null) -> file kedua terhapus dan kolom jadi null
        $this->putJson('/api/profile', [
            'profile_picture' => null,
        ])->assertOk()
            ->assertJsonPath('data.profile_picture', null);

        $user->refresh();
        $this->assertNull($user->profile_picture);
        Storage::disk('public')->assertMissing(ltrim(str_replace('/storage/', '', $secondStoredPath), '/'));
    }

    public function test_profile_picture_rejects_payloads_over_2mb_and_invalid_formats(): void
    {
        Storage::fake('public');

        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);

        // 1. Base64 > 2 MB ditolak dengan 422
        $tooBigBase64 = 'data:image/jpeg;base64,' . base64_encode(str_repeat('X', ProfilePictureStorage::MAX_BYTES + 10));
        $this->putJson('/api/profile', [
            'profile_picture' => $tooBigBase64,
        ])->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonFragment(['message' => 'Ukuran foto profil maksimal 2MB. Silakan kompres atau pilih foto lain.']);

        // 2. Format tidak didukung (SVG) ditolak dengan 422
        $svgBase64 = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->putJson('/api/profile', [
            'profile_picture' => $svgBase64,
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        // 3. Multipart upload > 2048 KB ditolak validasi Laravel (422)
        $oversizedFile = UploadedFile::fake()->create('avatar_besar.jpg', 2100, 'image/jpeg');
        $this->put('/api/profile', [
            'profile_picture' => $oversizedFile,
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $admin->refresh();
        $this->assertNull($admin->profile_picture);
    }

    public function test_public_registration_enforces_2mb_limit_via_shared_helper(): void
    {
        Storage::fake('public');

        $dept = Department::create(['name' => 'Farmasi']);
        $pos = Position::create(['name' => 'Apoteker']);

        // > 2 MB ditolak 422
        $tooBigBase64 = 'data:image/jpeg;base64,' . base64_encode(str_repeat('Z', ProfilePictureStorage::MAX_BYTES + 5));
        $this->postJson('/api/public/employee-registrations', [
            'name'            => 'Calon Pegawai Satu',
            'nik_ktp'         => '1171010101010991',
            'email'           => 'calon1@rsucl.id',
            'phone'           => '081234567890',
            'gender'          => 'Perempuan',
            'department_id'   => $dept->id,
            'position_id'     => $pos->id,
            'profile_picture' => $tooBigBase64,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Ukuran foto profil maksimal 2MB. Silakan kompres atau pilih foto lain.');

        // <= 2 MB diterima 201
        $this->postJson('/api/public/employee-registrations', [
            'name'            => 'Calon Pegawai Satu',
            'nik_ktp'         => '1171010101010991',
            'email'           => 'calon1@rsucl.id',
            'phone'           => '081234567890',
            'gender'          => 'Perempuan',
            'department_id'   => $dept->id,
            'position_id'     => $pos->id,
            'profile_picture' => $this->tinyPngBase64(),
        ])->assertCreated()
            ->assertJsonPath('success', true);
    }
}

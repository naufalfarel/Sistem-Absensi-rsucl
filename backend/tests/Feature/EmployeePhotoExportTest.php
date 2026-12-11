<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class EmployeePhotoExportTest extends TestCase
{
    use RefreshDatabase;

    private function createFakeGdImageBytes(string $format, int $width = 240, int $height = 300): string
    {
        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 22, 163, 74);
        imagefill($img, 0, 0, $bg);

        ob_start();
        match ($format) {
            'png'  => imagepng($img),
            'webp' => imagewebp($img),
            default => imagejpeg($img, null, 85),
        };
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    public function test_non_admin_cannot_export_employee_photo_recap(): void
    {
        $staff = User::factory()->create(['role' => 'employee']);
        Sanctum::actingAs($staff);

        $this->getJson('/api/reports/employee-photos/export')->assertForbidden();
    }

    public function test_admin_can_export_multi_sheet_employee_photos_per_department_with_pj_and_positions(): void
    {
        Storage::fake('public');

        $admin = User::factory()->create(['name' => 'Admin HRD', 'role' => 'admin']);

        $deptFarmasi = Department::create(['name' => 'Farmasi / Poli Rawat Jalan']);
        $deptLong = Department::create(['name' => 'Instalasi Rawat Inap Cempaka Lima Gedung Selatan']);
        $deptIgd = Department::create(['name' => 'IGD']);

        $posKaru = Position::create(['name' => 'Kepala Ruangan']);
        $posApoteker = Position::create(['name' => 'Apoteker']);
        $posPerawat = Position::create(['name' => 'Perawat']);

        // Simpan foto real ke fake disk (JPEG, PNG, WEBP)
        Storage::disk('public')->put('profiles/pj_fauzan.jpg', $this->createFakeGdImageBytes('jpeg'));
        Storage::disk('public')->put('profiles/staff_png.png', $this->createFakeGdImageBytes('png'));
        Storage::disk('public')->put('profiles/staff_webp.webp', $this->createFakeGdImageBytes('webp'));

        // PJ Bagian yang unit induknya Farmasi, namun juga mengawasi IGD
        $pjUser = User::factory()->create([
            'name' => 'Fauzan PJ',
            'role' => 'pj_bagian',
            'pj_bagian_department_id' => $deptFarmasi->id,
            'profile_picture' => '/storage/profiles/pj_fauzan.jpg',
        ]);
        $pjUser->pjDepartments()->attach([$deptFarmasi->id, $deptIgd->id]);
        Employee::create([
            'user_id' => $pjUser->id,
            'department_id' => $deptFarmasi->id,
            'position_id' => $posKaru->id,
            'nik_ktp' => '1171010101010001',
            'nip' => '010120001',
            'status' => 'active',
        ]);

        // Pegawai aktif Farmasi dengan foto PNG dan NIP diawali angka 0
        $staffPngUser = User::factory()->create([
            'name' => 'Ani Apoteker',
            'role' => 'employee',
            'profile_picture' => '/storage/profiles/staff_png.png',
        ]);
        Employee::create([
            'user_id' => $staffPngUser->id,
            'department_id' => $deptFarmasi->id,
            'position_id' => $posApoteker->id,
            'nik_ktp' => '1171010101010002',
            'nip' => '020124001',
            'status' => 'active',
        ]);

        // Pegawai aktif Farmasi tanpa foto
        $staffNoPhotoUser = User::factory()->create([
            'name' => 'Budi Tanpa Foto',
            'role' => 'employee',
            'profile_picture' => null,
        ]);
        Employee::create([
            'user_id' => $staffNoPhotoUser->id,
            'department_id' => $deptFarmasi->id,
            'position_id' => $posApoteker->id,
            'nik_ktp' => '1171010101010003',
            'nip' => '020124002',
            'status' => 'active',
        ]);

        // Pegawai nonaktif -> harus dikecualikan
        $inactiveUser = User::factory()->create([
            'name' => 'Sari Sudah Resign',
            'role' => 'employee',
            'profile_picture' => '/storage/profiles/staff_png.png',
        ]);
        Employee::create([
            'user_id' => $inactiveUser->id,
            'department_id' => $deptFarmasi->id,
            'position_id' => $posApoteker->id,
            'nik_ktp' => '1171010101010004',
            'nip' => '020124003',
            'status' => 'inactive',
        ]);

        // Pegawai unit nama panjang dengan foto WEBP
        $longDeptUser = User::factory()->create([
            'name' => 'Citra Perawat WebP',
            'role' => 'employee',
            'profile_picture' => '/storage/profiles/staff_webp.webp',
        ]);
        Employee::create([
            'user_id' => $longDeptUser->id,
            'department_id' => $deptLong->id,
            'position_id' => $posPerawat->id,
            'nik_ktp' => '1171010101010005',
            'nip' => '010224010',
            'status' => 'active',
        ]);

        // Pegawai IGD aktif
        $igdUser = User::factory()->create([
            'name' => 'Dina Perawat IGD',
            'role' => 'employee',
            'profile_picture' => '/storage/profiles/staff_png.png',
        ]);
        Employee::create([
            'user_id' => $igdUser->id,
            'department_id' => $deptIgd->id,
            'position_id' => $posPerawat->id,
            'nik_ktp' => '1171010101010006',
            'nip' => '010224011',
            'status' => 'active',
        ]);

        Sanctum::actingAs($admin);

        $response = $this->get('/api/reports/employee-photos/export');
        $response->assertOk();
        $this->assertStringContainsString(
            'Rekap_Foto_Pegawai_RSUCL.xlsx',
            (string) $response->headers->get('content-disposition'),
        );

        $xlsxPath = $response->getFile()->getPathname();
        $spreadsheet = IOFactory::load($xlsxPath);

        $sheetTitles = $spreadsheet->getSheetNames();
        $this->assertSame('Ringkasan Unit Kerja', $sheetTitles[0]);
        $this->assertContains('Farmasi - Poli Rawat Jalan', $sheetTitles);
        $this->assertContains('IGD', $sheetTitles);
        foreach ($sheetTitles as $title) {
            $this->assertLessThanOrEqual(31, mb_strlen($title, 'UTF-8'));
        }

        // Cek sheet Farmasi - Poli Rawat Jalan
        $farmasiSheet = $spreadsheet->getSheetByName('Farmasi - Poli Rawat Jalan');
        $this->assertNotNull($farmasiSheet);
        $this->assertStringContainsString('Fauzan PJ', (string) $farmasiSheet->getCell('A5')->getValue());
        $this->assertSame('Fauzan PJ', (string) $farmasiSheet->getCell('B8')->getValue());
        $this->assertSame('Kepala Ruangan', (string) $farmasiSheet->getCell('E8')->getValue());
        $this->assertSame('PJ Bagian', (string) $farmasiSheet->getCell('F8')->getValue());

        // Ani Apoteker punya NIP dengan 0 di depan tetap utuh
        $this->assertSame('Ani Apoteker', (string) $farmasiSheet->getCell('B9')->getValue());
        $this->assertSame('020124001', (string) $farmasiSheet->getCell('C9')->getValue());
        $this->assertSame('Apoteker', (string) $farmasiSheet->getCell('E9')->getValue());
        $this->assertSame('Pegawai', (string) $farmasiSheet->getCell('F9')->getValue());

        // Budi Tanpa Foto menampilkan teks fallback rapi
        $this->assertSame('Budi Tanpa Foto', (string) $farmasiSheet->getCell('B10')->getValue());
        $this->assertSame('Belum ada foto', (string) $farmasiSheet->getCell('G10')->getValue());

        // Pegawai nonaktif tidak boleh ikut masuk (baris 11 harus kosong)
        $this->assertSame('', (string) $farmasiSheet->getCell('B11')->getValue());

        // Drawing foto pegawai tersemat pada G8 (Fauzan) & G9 (Ani)
        $farmasiDrawingCoords = collect($farmasiSheet->getDrawingCollection())
            ->map(fn ($d) => $d->getCoordinates())
            ->all();
        $this->assertContains('G8', $farmasiDrawingCoords);
        $this->assertContains('G9', $farmasiDrawingCoords);
        $this->assertNotContains('G10', $farmasiDrawingCoords);

        // Cek sheet IGD menampilkan Fauzan PJ sebagai PJ Bagian + Dina Perawat IGD
        $igdSheet = $spreadsheet->getSheetByName('IGD');
        $this->assertNotNull($igdSheet);
        $this->assertSame('Fauzan PJ', (string) $igdSheet->getCell('B8')->getValue());
        $this->assertSame('PJ Bagian', (string) $igdSheet->getCell('F8')->getValue());
        $this->assertSame('Dina Perawat IGD', (string) $igdSheet->getCell('B9')->getValue());
        $this->assertSame('Pegawai', (string) $igdSheet->getCell('F9')->getValue());

        $igdDrawingCoords = collect($igdSheet->getDrawingCollection())
            ->map(fn ($d) => $d->getCoordinates())
            ->all();
        $this->assertContains('G8', $igdDrawingCoords);
        $this->assertContains('G9', $igdDrawingCoords);

        // Cek sheet nama panjang dengan foto WebP tetap tersemat rapi sebagai gambar Excel
        $longSheetTitle = collect($sheetTitles)->first(fn ($t) => str_starts_with($t, 'Instalasi Rawat Inap'));
        $this->assertNotNull($longSheetTitle);
        $longSheet = $spreadsheet->getSheetByName($longSheetTitle);
        $this->assertSame('Citra Perawat WebP', (string) $longSheet->getCell('B8')->getValue());
        $longDrawingCoords = collect($longSheet->getDrawingCollection())
            ->map(fn ($d) => $d->getCoordinates())
            ->all();
        $this->assertContains('G8', $longDrawingCoords);

        // Uji filter 1 unit kerja spesifik -> hanya menghasilkan 1 sheet unit tersebut
        $singleRes = $this->get('/api/reports/employee-photos/export?department_id=' . $deptIgd->id);
        $singleRes->assertOk();
        $singleBook = IOFactory::load($singleRes->getFile()->getPathname());
        $this->assertSame(['IGD'], $singleBook->getSheetNames());

        // Pastikan file thumbnail sementara di temp_exports sudah dibersihkan
        $tempDir = storage_path('app/temp_exports');
        $leftoverThumbs = is_dir($tempDir) ? glob($tempDir . DIRECTORY_SEPARATOR . 'emp_photo_*.jpg') : [];
        $this->assertEmpty($leftoverThumbs);
    }
}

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
        $this->getJson('/api/reports/employee-photos/export-zip')->assertForbidden();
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

    public function test_zip_stream_for_469_employees_contains_all_photos_and_index(): void
    {
        Storage::fake('public');
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $department = Department::create(['name' => 'Unit Uji']);
        $photo = $this->createFakeGdImageBytes('jpg', 480, 600);
        Storage::disk('public')->put('profiles/test.jpg', $photo);
        for ($i = 1; $i <= 469; $i++) {
            $user = User::factory()->create([
                'role' => 'employee', 'name' => "Staf $i",
                'profile_picture' => '/storage/profiles/test.jpg',
            ]);
            Employee::create([
                'user_id' => $user->id, 'department_id' => $department->id,
                'nik_ktp' => (string) (1000000000000000 + $i), 'status' => 'active',
            ]);
        }

        $response = $this->get('/api/reports/employee-photos/export-zip');
        $response->assertOk()->assertDownload('Foto_ID_Card_Pegawai_RSUCL.zip');
        $path = tempnam(sys_get_temp_dir(), 'photo_stream_');
        $out = fopen($path, 'wb');
        $chunks = 0;
        $zip = new \ZipArchive();
        try {
            ob_start(function ($chunk) use ($out, &$chunks) {
                if ($chunk !== '') {
                    $chunks++;
                    fwrite($out, $chunk);
                }
                return '';
            });
            try {
                $response->sendContent();
            } finally {
                ob_end_flush();
                fclose($out);
            }
            $this->assertGreaterThan(1, $chunks);
            $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true);
            $this->assertNotFalse($zip->locateName('Data_Indeks_Cetak_ID_Card.xlsx'));
            $count = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (str_ends_with($zip->getNameIndex($i), '.jpg')) {
                    $this->assertSame($photo, $zip->getFromIndex($i));
                    $count++;
                }
            }
            $this->assertSame(469, $count);
        } finally {
            if ($zip->filename !== '') {
                $zip->close();
            }
            @unlink($path);
        }
    }

    public function test_admin_can_download_id_card_zip_archive_with_full_res_photos_and_excel_index(): void
    {
        Storage::fake('public');

        $admin = User::factory()->create(['name' => 'Admin HRD', 'role' => 'admin']);
        $deptFarmasi = Department::create(['name' => 'Farmasi / Poli Rawat Jalan']);
        $deptIgd = Department::create(['name' => 'IGD']);
        $posKaru = Position::create(['name' => 'Kepala Ruangan']);
        $posApoteker = Position::create(['name' => 'Apoteker']);
        $posPerawat = Position::create(['name' => 'Perawat']);

        Storage::disk('public')->put('profiles/pj_hd.jpg', $this->createFakeGdImageBytes('jpeg', 480, 600));
        Storage::disk('public')->put('profiles/staff_hd.png', $this->createFakeGdImageBytes('png', 480, 600));
        Storage::disk('public')->put('profiles/staff_hd.webp', $this->createFakeGdImageBytes('webp', 480, 600));

        $pjUser = User::factory()->create([
            'name' => 'Fauzan PJ',
            'role' => 'pj_bagian',
            'pj_bagian_department_id' => $deptFarmasi->id,
            'profile_picture' => '/storage/profiles/pj_hd.jpg',
        ]);
        $pjUser->pjDepartments()->attach([$deptFarmasi->id, $deptIgd->id]);
        Employee::create([
            'user_id' => $pjUser->id,
            'department_id' => $deptFarmasi->id,
            'position_id' => $posKaru->id,
            'nik_ktp' => '1171010101010201',
            'nip' => '010120001',
            'status' => 'active',
        ]);

        $staffPngUser = User::factory()->create([
            'name' => 'Ani Apoteker',
            'role' => 'employee',
            'profile_picture' => '/storage/profiles/staff_hd.png',
        ]);
        Employee::create([
            'user_id' => $staffPngUser->id,
            'department_id' => $deptFarmasi->id,
            'position_id' => $posApoteker->id,
            'nik_ktp' => '1171010101010202',
            'nip' => '020124001',
            'status' => 'active',
        ]);

        $staffWebpUser = User::factory()->create([
            'name' => 'Citra Perawat WebP',
            'role' => 'employee',
            'profile_picture' => '/storage/profiles/staff_hd.webp',
        ]);
        Employee::create([
            'user_id' => $staffWebpUser->id,
            'department_id' => $deptIgd->id,
            'position_id' => $posPerawat->id,
            'nik_ktp' => '1171010101010203',
            'nip' => '010224010',
            'status' => 'active',
        ]);

        $noPhotoUser = User::factory()->create([
            'name' => 'Budi Belum Ada Foto',
            'role' => 'employee',
            'profile_picture' => null,
        ]);
        Employee::create([
            'user_id' => $noPhotoUser->id,
            'department_id' => $deptIgd->id,
            'position_id' => $posPerawat->id,
            'nik_ktp' => '1171010101010204',
            'nip' => '010224011',
            'status' => 'active',
        ]);

        // Pegawai nonaktif tidak boleh ikut masuk arsip ZIP
        $inactiveUser = User::factory()->create([
            'name' => 'Resign Pegawai',
            'role' => 'employee',
            'profile_picture' => '/storage/profiles/staff_hd.png',
        ]);
        Employee::create([
            'user_id' => $inactiveUser->id,
            'department_id' => $deptIgd->id,
            'position_id' => $posPerawat->id,
            'nik_ktp' => '1171010101010205',
            'nip' => '010224099',
            'status' => 'inactive',
        ]);

        Sanctum::actingAs($admin);

        $res = $this->get('/api/reports/employee-photos/export-zip');
        $res->assertOk();
        $this->assertStringContainsString(
            'Foto_ID_Card_Pegawai_RSUCL.zip',
            (string) $res->headers->get('content-disposition'),
        );

        $res->assertHeader('Content-Type', 'application/zip')->assertHeader('X-Accel-Buffering', 'no');
        $zipPath = tempnam(sys_get_temp_dir(), 'photo_zip_');
        file_put_contents($zipPath, $res->streamedContent());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = $zip->getNameIndex($i);
        }

        // Pastikan file indeks Excel dan seluruh foto asli beresolusi penuh (480x600) ada di folder unit masing-masing
        $this->assertContains('Data_Indeks_Cetak_ID_Card.xlsx', $entries);
        $this->assertContains('Farmasi - Poli Rawat Jalan/PJ - 010120001 - Fauzan PJ - Kepala Ruangan.jpg', $entries);
        $this->assertContains('Farmasi - Poli Rawat Jalan/020124001 - Ani Apoteker - Apoteker.png', $entries);
        $this->assertContains('IGD/PJ - 010120001 - Fauzan PJ - Kepala Ruangan.jpg', $entries);
        // WebP dikonversi menjadi JPG beresolusi penuh agar kompatibel di CorelDraw/Photoshop
        $this->assertContains('IGD/010224010 - Citra Perawat WebP - Perawat.jpg', $entries);

        // Pastikan pegawai nonaktif tidak ikut
        foreach ($entries as $entry) {
            $this->assertStringNotContainsString('Resign Pegawai', $entry);
        }

        // Verifikasi resolusi foto tetap asli HD (480x600), bukan diperkecil menjadi 120px
        $aniPngBytes = $zip->getFromName('Farmasi - Poli Rawat Jalan/020124001 - Ani Apoteker - Apoteker.png');
        $aniInfo = getimagesizefromstring((string) $aniPngBytes);
        $this->assertSame(480, $aniInfo[0]);
        $this->assertSame(600, $aniInfo[1]);

        $citraJpgBytes = $zip->getFromName('IGD/010224010 - Citra Perawat WebP - Perawat.jpg');
        $citraInfo = getimagesizefromstring((string) $citraJpgBytes);
        $this->assertSame(480, $citraInfo[0]);
        $this->assertSame(600, $citraInfo[1]);

        // Verifikasi isi Data_Indeks_Cetak_ID_Card.xlsx di dalam ZIP
        $indexBinary = $zip->getFromName('Data_Indeks_Cetak_ID_Card.xlsx');
        $indexTempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'idx_' . uniqid() . '.xlsx';
        file_put_contents($indexTempPath, $indexBinary);

        try {
            $indexBook = IOFactory::load($indexTempPath);
            $sheet = $indexBook->getActiveSheet();

            // Baris 7: Fauzan PJ (Farmasi), Baris 8: Ani Apoteker (NIP 020124001 tetap string)
            $this->assertSame('020124001', (string) $sheet->getCell('F8')->getValue());
            $this->assertSame('Farmasi - Poli Rawat Jalan/020124001 - Ani Apoteker - Apoteker.png', (string) $sheet->getCell('D8')->getValue());
            $this->assertSame('Siap Cetak', (string) $sheet->getCell('J8')->getValue());

            // Baris 10: Budi Belum Ada Foto di IGD
            $this->assertSame('Budi Belum Ada Foto', (string) $sheet->getCell('E10')->getValue());
            $this->assertSame('Belum Ada Foto', (string) $sheet->getCell('J10')->getValue());
        } finally {
            @unlink($indexTempPath);
            $zip->close();
            @unlink($zipPath);
        }

        // Uji filter 1 unit kerja (IGD saja)
        $filteredRes = $this->get('/api/reports/employee-photos/export-zip?department_id=' . $deptIgd->id);
        $filteredRes->assertOk();
        $filteredZipPath = tempnam(sys_get_temp_dir(), 'photo_zip_');
        file_put_contents($filteredZipPath, $filteredRes->streamedContent());
        $filteredZip = new \ZipArchive();
        $this->assertTrue($filteredZip->open($filteredZipPath) === true);

        $filteredEntries = [];
        for ($i = 0; $i < $filteredZip->numFiles; $i++) {
            $filteredEntries[] = $filteredZip->getNameIndex($i);
        }
        $filteredZip->close();
        @unlink($filteredZipPath);

        $this->assertContains('IGD/010224010 - Citra Perawat WebP - Perawat.jpg', $filteredEntries);
        foreach ($filteredEntries as $entry) {
            $this->assertStringNotContainsString('Ani Apoteker', $entry);
        }

        // Pastikan file konversi sementara di temp_exports sudah dibersihkan
        $tempDir = storage_path('app/temp_exports');
        $leftoverPrintFiles = is_dir($tempDir) ? glob($tempDir . DIRECTORY_SEPARATOR . 'print_photo_*.jpg') : [];
        $this->assertEmpty($leftoverPrintFiles);
    }
}

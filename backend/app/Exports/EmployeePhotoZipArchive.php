<?php

namespace App\Exports;

use App\Exports\Support\ActiveEmployeeDepartmentDataset;
use App\Exports\Support\EmployeePhotoThumbnailer;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;
use ZipArchive;

/**
 * Mengemas seluruh foto profil asli pegawai aktif (beresolusi penuh & orientasi EXIF benar)
 * ke dalam satu arsip ZIP, tersusun rapi ke dalam folder per Unit Kerja beserta file indeks Excel
 * `Data_Indeks_Cetak_ID_Card.xlsx` untuk kebutuhan cetak ID Card / percetakan.
 */
class EmployeePhotoZipArchive
{
    public function build(?int $departmentId = null): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia di server.');
        }

        $dataset = ActiveEmployeeDepartmentDataset::build($departmentId);
        $thumbnailer = new EmployeePhotoThumbnailer();

        $tempDir = storage_path('app/temp_exports');
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }

        $zipPath = $tempDir . DIRECTORY_SEPARATOR . 'foto_id_card_' . uniqid('', true) . '.zip';
        $zip = new ZipArchive();

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat arsip ZIP foto pegawai.');
        }

        $usedFolderNames = [];
        $indexRows = [];

        try {
            foreach ($dataset['departments'] as $group) {
                $deptName = $group['department_name'];
                $folderName = ActiveEmployeeDepartmentDataset::sanitizeUniqueName(
                    $deptName,
                    $usedFolderNames,
                    60,
                    'Unit Kerja'
                );

                $zip->addEmptyDir($folderName);
                $usedFilenamesInFolder = [];

                foreach ($group['employees'] as $row) {
                    $ready = $thumbnailer->preparePrintReadyFile($row['profile_picture']);

                    if ($ready !== null) {
                        $pjPrefix = $row['role_label'] === 'PJ Bagian' ? 'PJ - ' : '';
                        $nipPart = ($row['nip'] !== '' && $row['nip'] !== '-') ? $row['nip'] : 'TanpaNIP';
                        $rawFileBase = "{$pjPrefix}{$nipPart} - {$row['name']} - {$row['position']}";

                        $safeBase = ActiveEmployeeDepartmentDataset::sanitizeUniqueName(
                            $rawFileBase,
                            $usedFilenamesInFolder,
                            95,
                            'Pegawai'
                        );

                        $fileName = "{$safeBase}.{$ready['ext']}";
                        $zipEntryPath = "{$folderName}/{$fileName}";

                        $zip->addFile($ready['path'], $zipEntryPath);

                        $indexRows[] = [
                            'folder_name'  => $folderName,
                            'file_name'    => $fileName,
                            'zip_path'     => $zipEntryPath,
                            'name'         => $row['name'],
                            'nip'          => $row['nip'],
                            'department'   => $row['department'],
                            'position'     => $row['position'],
                            'role_label'   => $row['role_label'],
                            'photo_status' => 'Siap Cetak',
                        ];
                    } else {
                        $indexRows[] = [
                            'folder_name'  => $folderName,
                            'file_name'    => '-',
                            'zip_path'     => '-',
                            'name'         => $row['name'],
                            'nip'          => $row['nip'],
                            'department'   => $row['department'],
                            'position'     => $row['position'],
                            'role_label'   => $row['role_label'],
                            'photo_status' => 'Belum Ada Foto',
                        ];
                    }
                }
            }

            $indexBinary = Excel::raw(new EmployeeIdCardIndexExport($indexRows), ExcelWriter::XLSX);
            $zip->addFromString('Data_Indeks_Cetak_ID_Card.xlsx', $indexBinary);

            $zip->close();
            $thumbnailer->cleanup();

            return $zipPath;
        } catch (\Throwable $e) {
            @$zip->close();
            $thumbnailer->cleanup();
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
            throw $e;
        }
    }
}

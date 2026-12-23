<?php

namespace App\Exports;

use App\Exports\Support\ActiveEmployeeDepartmentDataset;
use App\Exports\Support\EmployeePhotoThumbnailer;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/**
 * Mengemas seluruh foto profil asli pegawai aktif (beresolusi penuh & orientasi EXIF benar)
 * ke dalam satu arsip ZIP, tersusun rapi ke dalam folder per Unit Kerja beserta file indeks Excel
 * `Data_Indeks_Cetak_ID_Card.xlsx` untuk kebutuhan cetak ID Card / percetakan.
 */
class EmployeePhotoZipArchive
{
    public function stream(?int $departmentId = null): void
    {
        if (function_exists('set_time_limit') && PHP_SAPI !== 'cli') {
            @set_time_limit(300);
        }

        $dataset = ActiveEmployeeDepartmentDataset::build($departmentId);
        $thumbnailer = new EmployeePhotoThumbnailer();
        // JPEG, PNG dan XLSX sudah terkompresi. Kirim langsung tanpa arsip sementara.
        $zip = new ZipStream(
            defaultCompressionMethod: CompressionMethod::STORE,
            sendHttpHeaders: false,
            flushOutput: true,
        );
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

                $zip->addDirectory($folderName);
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

                        $zip->addFileFromPath($zipEntryPath, $ready['path'], exactSize: filesize($ready['path']));
                        // ZipStream sudah selesai membaca berkas hasil konversi ini.
                        $thumbnailer->cleanup();

                        $indexRows[] = [
                            'folder_name'  => $folderName,
                            'file_name'    => $fileName,
                            'zip_path'     => $zipEntryPath,
                            'name'         => $row['name'],
                            'nip'          => $row['nip'],
                            'department'   => $row['department'],
                            'position'     => $row['position'],
                            'role_label'   => $row['role_label'],
                            'photo_status' => !empty($ready['original']) ? 'Foto Asli - Periksa Orientasi/Format' : 'Siap Cetak',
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
                            'photo_status' => $row['profile_picture'] ? 'Foto Tidak Terbaca' : 'Belum Ada Foto',
                        ];
                    }
                }
            }

            $indexBinary = Excel::raw(new EmployeeIdCardIndexExport($indexRows), ExcelWriter::XLSX);
            $zip->addFile('Data_Indeks_Cetak_ID_Card.xlsx', $indexBinary);
            $zip->finish();
        } finally {
            $thumbnailer->cleanup();
        }
    }
}

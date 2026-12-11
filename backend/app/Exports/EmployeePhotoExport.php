<?php

namespace App\Exports;

use App\Exports\Sheets\EmployeePhotoDepartmentSheet;
use App\Exports\Sheets\EmployeePhotoSummarySheet;
use App\Exports\Support\ActiveEmployeeDepartmentDataset;
use App\Exports\Support\EmployeePhotoThumbnailer;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class EmployeePhotoExport implements WithMultipleSheets
{
    private readonly EmployeePhotoThumbnailer $thumbnailer;

    public function __construct(private readonly ?int $departmentId = null)
    {
        $this->thumbnailer = new EmployeePhotoThumbnailer();
    }

    public function sheets(): array
    {
        $dataset = ActiveEmployeeDepartmentDataset::build($this->departmentId);

        $usedSheetTitles = [];
        $includeSummary = $this->departmentId === null;
        if ($includeSummary) {
            $usedSheetTitles[] = 'ringkasan unit kerja';
        }

        $departmentSheets = [];
        $summaryRows = [];

        foreach ($dataset['departments'] as $group) {
            $deptName = $group['department_name'];
            $rows = $group['employees'];

            $homeEmployees = collect($rows)->filter(
                fn (array $row) => $group['department_id'] === null || $row['home_department'] === $deptName
            );
            $withPhotoCount = $homeEmployees->filter(
                fn (array $row) => $this->thumbnailer->resolveSourcePath($row['profile_picture']) !== null
            )->count();

            $summaryRows[] = [
                'department_name' => $deptName,
                'pj_names'        => $group['pj_names'],
                'active_count'    => $group['unit_active_count'],
                'with_photo'      => $withPhotoCount,
                'without_photo'   => max(0, $group['unit_active_count'] - $withPhotoCount),
            ];

            $rawTitle = $group['department_id'] === null ? 'Belum Ada Unit' : $deptName;
            $sheetTitle = ActiveEmployeeDepartmentDataset::sanitizeUniqueName($rawTitle, $usedSheetTitles, 31);

            $departmentSheets[] = new EmployeePhotoDepartmentSheet(
                $sheetTitle,
                $deptName,
                $group['pj_names'],
                $rows,
                $this->thumbnailer,
            );
        }

        if ($includeSummary) {
            return array_merge(
                [new EmployeePhotoSummarySheet($summaryRows, $dataset['total_unique_active'])],
                $departmentSheets,
            );
        }

        return !empty($departmentSheets)
            ? $departmentSheets
            : [new EmployeePhotoSummarySheet([], 0)];
    }

    public function cleanupTempFiles(): void
    {
        $this->thumbnailer->cleanup();
    }
}

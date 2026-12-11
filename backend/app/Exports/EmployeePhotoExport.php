<?php

namespace App\Exports;

use App\Exports\Sheets\EmployeePhotoDepartmentSheet;
use App\Exports\Sheets\EmployeePhotoSummarySheet;
use App\Exports\Support\EmployeePhotoThumbnailer;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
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
        $activeEmployees = Employee::with(['user', 'department', 'position'])
            ->where('status', 'active')
            ->whereHas('user')
            ->get();

        // Kumpulkan daftar PJ Bagian aktif per unit kerja yang diawasi (pivot pjDepartments + fallback legacy)
        $pjUsers = User::with(['employee.user', 'employee.department', 'employee.position', 'pjDepartments'])
            ->where('role', 'pj_bagian')
            ->get();

        $pjEmployeesByDept = [];
        foreach ($pjUsers as $pjUser) {
            if (!$pjUser->employee || $pjUser->employee->status !== 'active') {
                continue;
            }
            foreach ($pjUser->getPjDepartmentIds() as $supervisedDeptId) {
                $pjEmployeesByDept[$supervisedDeptId][] = $pjUser->employee;
            }
        }

        $departments = Department::query()
            ->when($this->departmentId, fn ($q) => $q->where('id', $this->departmentId))
            ->orderBy('name')
            ->get();

        $usedSheetTitles = [];
        $includeSummary = $this->departmentId === null;
        if ($includeSummary) {
            $usedSheetTitles[] = 'ringkasan unit kerja';
        }

        $departmentSheets = [];
        $summaryRows = [];

        foreach ($departments as $dept) {
            $deptPjList = collect($pjEmployeesByDept[$dept->id] ?? [])
                ->unique('id')
                ->sortBy(fn (Employee $e) => mb_strtolower($e->user?->name ?? '', 'UTF-8'))
                ->values();

            $pjEmployeeIds = $deptPjList->pluck('id')->all();

            $deptRegularList = $activeEmployees
                ->where('department_id', $dept->id)
                ->reject(fn (Employee $e) => in_array($e->id, $pjEmployeeIds, true))
                ->sortBy(fn (Employee $e) => mb_strtolower($e->user?->name ?? '', 'UTF-8'))
                ->values();

            $rows = [];
            foreach ($deptPjList as $pjEmp) {
                $rows[] = $this->mapEmployeeRow($pjEmp, $dept->name, 'PJ Bagian');
            }
            foreach ($deptRegularList as $regEmp) {
                $rows[] = $this->mapEmployeeRow($regEmp, $dept->name, 'Pegawai');
            }

            $pjNames = $deptPjList
                ->map(fn (Employee $e) => $e->user?->name)
                ->filter()
                ->implode(', ');

            $unitActiveList = $activeEmployees->where('department_id', $dept->id);
            $withPhotoCount = $unitActiveList->filter(
                fn (Employee $e) => $this->thumbnailer->resolveSourcePath($e->user?->profile_picture) !== null
            )->count();

            $summaryRows[] = [
                'department_name' => $dept->name,
                'pj_names'        => $pjNames,
                'active_count'    => $unitActiveList->count(),
                'with_photo'      => $withPhotoCount,
                'without_photo'   => max(0, $unitActiveList->count() - $withPhotoCount),
            ];

            $sheetTitle = $this->sanitizeSheetTitle($dept->name, $usedSheetTitles);
            $departmentSheets[] = new EmployeePhotoDepartmentSheet(
                $sheetTitle,
                $dept->name,
                $pjNames,
                $rows,
                $this->thumbnailer,
            );
        }

        // Sertakan tab tambahan bila ada pegawai aktif yang belum ditetapkan unit kerjanya
        if ($this->departmentId === null) {
            $unassigned = $activeEmployees
                ->whereNull('department_id')
                ->sortBy(fn (Employee $e) => mb_strtolower($e->user?->name ?? '', 'UTF-8'))
                ->values();

            if ($unassigned->isNotEmpty()) {
                $unassignedRows = $unassigned->map(
                    fn (Employee $e) => $this->mapEmployeeRow($e, 'Belum Ada Unit Kerja', 'Pegawai')
                )->all();

                $withPhotoCount = $unassigned->filter(
                    fn (Employee $e) => $this->thumbnailer->resolveSourcePath($e->user?->profile_picture) !== null
                )->count();

                $summaryRows[] = [
                    'department_name' => 'Belum Ada Unit Kerja',
                    'pj_names'        => '-',
                    'active_count'    => $unassigned->count(),
                    'with_photo'      => $withPhotoCount,
                    'without_photo'   => max(0, $unassigned->count() - $withPhotoCount),
                ];

                $sheetTitle = $this->sanitizeSheetTitle('Belum Ada Unit', $usedSheetTitles);
                $departmentSheets[] = new EmployeePhotoDepartmentSheet(
                    $sheetTitle,
                    'Belum Ada Unit Kerja',
                    '-',
                    $unassignedRows,
                    $this->thumbnailer,
                );
            }
        }

        if ($includeSummary) {
            return array_merge(
                [new EmployeePhotoSummarySheet($summaryRows, $activeEmployees->count())],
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

    /**
     * @return array{
     *   name: string,
     *   nip: string,
     *   department: string,
     *   position: string,
     *   role_label: string,
     *   profile_picture: ?string
     * }
     */
    private function mapEmployeeRow(Employee $employee, string $sheetDeptName, string $roleLabel): array
    {
        $homeDeptName = $employee->department?->name;
        $displayDept = ($roleLabel === 'PJ Bagian' && $homeDeptName && $homeDeptName !== $sheetDeptName)
            ? "{$sheetDeptName} (Induk: {$homeDeptName})"
            : ($homeDeptName ?: $sheetDeptName);

        return [
            'name'            => $employee->user?->name ?? 'Pegawai',
            'nip'             => (string) ($employee->nip ?? '-'),
            'department'      => $displayDept,
            'position'        => $employee->position?->name ?? '-',
            'role_label'      => $roleLabel,
            'profile_picture' => $employee->user?->profile_picture,
        ];
    }

    /**
     * Membersihkan karakter terlarang Excel (`\ / ? * [ ] :`), membatasi maksimal 31 karakter,
     * dan memastikan nama tab unik antar seluruh sheet.
     *
     * @param  array<int, string>  $usedTitlesLower
     */
    private function sanitizeSheetTitle(string $rawTitle, array &$usedTitlesLower): string
    {
        $cleaned = preg_replace('/[\\\\\/\?\*\[\]\:]+/', ' - ', $rawTitle) ?? '';
        $cleaned = trim(str_replace("'", '', $cleaned));
        $cleaned = preg_replace('/\s+/', ' ', $cleaned) ?? '';

        if ($cleaned === '') {
            $cleaned = 'Unit Kerja';
        }

        $base = mb_substr($cleaned, 0, 31, 'UTF-8');
        $candidate = $base;
        $suffix = 2;

        while (in_array(mb_strtolower($candidate, 'UTF-8'), $usedTitlesLower, true)) {
            $tag = " ({$suffix})";
            $maxBaseLen = 31 - mb_strlen($tag, 'UTF-8');
            $candidate = mb_substr($cleaned, 0, max(1, $maxBaseLen), 'UTF-8') . $tag;
            $suffix++;
        }

        $usedTitlesLower[] = mb_strtolower($candidate, 'UTF-8');
        return $candidate;
    }
}

<?php

namespace App\Exports\Support;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;

/**
 * Menyusun dataset terstruktur pegawai aktif dan PJ Bagian per Unit Kerja.
 * Digunakan bersama oleh ekspor Excel Rekap Foto maupun arsip ZIP foto asli ID Card
 * agar pengelompokan unit kerja, urutan nama, dan resolusi PJ Bagian selalu identik.
 */
class ActiveEmployeeDepartmentDataset
{
    /**
     * @return array{
     *   total_unique_active: int,
     *   departments: array<int, array{
     *     department_id: ?int,
     *     department_name: string,
     *     pj_names: string,
     *     unit_active_count: int,
     *     employees: array<int, array{
     *       employee_id: int,
     *       name: string,
     *       nip: string,
     *       nik_ktp: string,
     *       department: string,
     *       home_department: ?string,
     *       position: string,
     *       role_label: string,
     *       profile_picture: ?string
     *     }>
     *   }>
     * }
     */
    public static function build(?int $departmentId = null): array
    {
        $activeEmployees = Employee::with(['user', 'department', 'position'])
            ->where('status', 'active')
            ->whereHas('user')
            ->get();

        // Kumpulkan seluruh PJ Bagian aktif per unit kerja yang diawasi (multi-unit via pivot + fallback legacy)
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
            ->when($departmentId, fn ($q) => $q->where('id', $departmentId))
            ->orderBy('name')
            ->get();

        $groups = [];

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
                $rows[] = self::mapEmployee($pjEmp, $dept->name, 'PJ Bagian');
            }
            foreach ($deptRegularList as $regEmp) {
                $rows[] = self::mapEmployee($regEmp, $dept->name, 'Pegawai');
            }

            $pjNames = $deptPjList
                ->map(fn (Employee $e) => $e->user?->name)
                ->filter()
                ->implode(', ');

            $groups[] = [
                'department_id'     => $dept->id,
                'department_name'   => $dept->name,
                'pj_names'          => $pjNames,
                'unit_active_count' => $activeEmployees->where('department_id', $dept->id)->count(),
                'employees'         => $rows,
            ];
        }

        // Sertakan kelompok khusus jika ada pegawai aktif yang belum ditetapkan unit kerjanya
        if ($departmentId === null) {
            $unassigned = $activeEmployees
                ->whereNull('department_id')
                ->sortBy(fn (Employee $e) => mb_strtolower($e->user?->name ?? '', 'UTF-8'))
                ->values();

            if ($unassigned->isNotEmpty()) {
                $groups[] = [
                    'department_id'     => null,
                    'department_name'   => 'Belum Ada Unit Kerja',
                    'pj_names'          => '-',
                    'unit_active_count' => $unassigned->count(),
                    'employees'         => $unassigned->map(
                        fn (Employee $e) => self::mapEmployee($e, 'Belum Ada Unit Kerja', 'Pegawai')
                    )->all(),
                ];
            }
        }

        return [
            'total_unique_active' => $activeEmployees->count(),
            'departments'         => $groups,
        ];
    }

    /**
     * Membersihkan nama tab Excel atau nama folder/file dari karakter ilegal,
     * membatasi panjang maksimum, dan menjamin keunikan tanpa tabrakan nama.
     *
     * @param  array<int, string>  $usedLower
     */
    public static function sanitizeUniqueName(
        string $rawName,
        array &$usedLower,
        int $maxLength = 31,
        string $fallback = 'Unit Kerja'
    ): string {
        $cleaned = preg_replace('/[\\\\\/\?\*\[\]\:\"\<\>\|]+/', ' - ', $rawName) ?? '';
        $cleaned = trim(str_replace("'", '', $cleaned));
        $cleaned = preg_replace('/\s+/', ' ', $cleaned) ?? '';

        if ($cleaned === '') {
            $cleaned = $fallback;
        }

        $base = mb_substr($cleaned, 0, $maxLength, 'UTF-8');
        $candidate = $base;
        $suffix = 2;

        while (in_array(mb_strtolower($candidate, 'UTF-8'), $usedLower, true)) {
            $tag = " ({$suffix})";
            $maxBaseLen = $maxLength - mb_strlen($tag, 'UTF-8');
            $candidate = mb_substr($cleaned, 0, max(1, $maxBaseLen), 'UTF-8') . $tag;
            $suffix++;
        }

        $usedLower[] = mb_strtolower($candidate, 'UTF-8');
        return $candidate;
    }

    /**
     * @return array{
     *   employee_id: int,
     *   name: string,
     *   nip: string,
     *   nik_ktp: string,
     *   department: string,
     *   home_department: ?string,
     *   position: string,
     *   role_label: string,
     *   profile_picture: ?string
     * }
     */
    private static function mapEmployee(Employee $employee, string $sheetDeptName, string $roleLabel): array
    {
        $homeDeptName = $employee->department?->name;
        $displayDept = ($roleLabel === 'PJ Bagian' && $homeDeptName && $homeDeptName !== $sheetDeptName)
            ? "{$sheetDeptName} (Induk: {$homeDeptName})"
            : ($homeDeptName ?: $sheetDeptName);

        return [
            'employee_id'     => (int) $employee->id,
            'name'            => $employee->user?->name ?? 'Pegawai',
            'nip'             => (string) ($employee->nip ?? '-'),
            'nik_ktp'         => (string) ($employee->nik_ktp ?? ''),
            'department'      => $displayDept,
            'home_department' => $homeDeptName,
            'position'        => $employee->position?->name ?? '-',
            'role_label'      => $roleLabel,
            'profile_picture' => $employee->user?->profile_picture,
        ];
    }
}

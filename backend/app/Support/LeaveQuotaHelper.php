<?php

namespace App\Support;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * LeaveQuotaHelper
 *
 * Helper statis untuk mengelola kuota cuti tahunan karyawan.
 *
 * ## Pendekatan: Hitung Dinamis
 * Sisa kuota dihitung secara langsung (on-the-fly) dari total hari cuti
 * berstatus 'approved' dan bertipe 'cuti' dalam periode berjalan.
 * Tidak menggunakan tabel saldo terpisah (leave_balances) agar selalu
 * konsisten dan tidak membutuhkan scheduled job yang bisa gagal.
 *
 * ## Kebijakan Carry-Over
 * Sisa kuota tahun lalu HANGUS saat periode baru dimulai. Kuota tidak
 * dibawa ke periode berikutnya (no carry-over). Kebijakan ini dapat
 * diubah di sini jika diinginkan di kemudian hari.
 *
 * ## Jenis Cuti & Kuota
 * HANYA tipe 'cuti' (cuti tahunan) yang dibatasi kuota.
 * Tipe 'izin' dan 'sakit' TIDAK ADA BATAS kuota (by design).
 *
 * ## Konfigurasi (dapat diubah admin via UI Settings)
 * - leave_reset_month       : Bulan reset (1-12, default: 4 = April)
 * - leave_reset_day         : Tanggal reset (1-31, default: 1)
 * - annual_leave_quota_days : Jumlah hari kuota per tahun (default: 12)
 */
class LeaveQuotaHelper
{
    /**
     * Menghitung awal periode kuota cuti yang sedang berjalan.
     *
     * Logika:
     * - Ambil tanggal reset dari setting (bulan + tanggal).
     * - Jika tanggal reset di tahun ini sudah lewat (atau hari ini),
     *   periode berjalan dimulai dari tahun ini.
     * - Jika tanggal reset di tahun ini BELUM terjadi,
     *   periode berjalan dimulai dari tahun lalu.
     *
     * Contoh (reset 1 April):
     * - Hari ini 13 Juli 2026 → periode mulai 1 April 2026
     * - Hari ini 15 Maret 2026 → periode mulai 1 April 2025
     *
     * @param Carbon $now Waktu referensi (biasanya Carbon::now())
     * @return Carbon Awal periode kuota berjalan (jam 00:00:00)
     */
    public static function currentPeriodStart(Carbon $now): Carbon
    {
        $month = (int) Setting::get('leave_reset_month', '1');
        $day   = (int) Setting::get('leave_reset_day', '1');

        // Normalisasi: pastikan hari valid untuk bulan tersebut
        $daysInMonth = Carbon::create($now->year, $month, 1)->daysInMonth;
        $day = min($day, $daysInMonth);

        // Tanggal reset tahun ini
        $resetThisYear = Carbon::create($now->year, $month, $day, 0, 0, 0);

        if ($now->gte($resetThisYear)) {
            // Tanggal reset sudah lewat tahun ini → periode dimulai tahun ini
            return $resetThisYear;
        } else {
            // Tanggal reset belum tiba tahun ini → periode dimulai tahun lalu
            $daysInMonthLastYear = Carbon::create($now->year - 1, $month, 1)->daysInMonth;
            $dayLastYear = min($day, $daysInMonthLastYear);
            return Carbon::create($now->year - 1, $month, $dayLastYear, 0, 0, 0);
        }
    }

    /**
     * Menghitung total hari cuti (type='cuti') berstatus 'approved'
     * dalam periode berjalan untuk karyawan tertentu.
     *
     * Digunakan untuk TAMPILAN "hari terpakai" di UI.
     *
     * @param Employee $employee
     * @param Carbon   $now
     * @return int Total hari cuti yang sudah disetujui dalam periode ini
     */
    public static function usedDays(Employee $employee, Carbon $now): int
    {
        return self::countDays($employee, $now, ['approved']);
    }

    /**
     * Menghitung total hari cuti (type='cuti') yang sudah "dipesan"
     * (status: pending ATAU approved) dalam periode berjalan.
     *
     * Digunakan untuk VALIDASI saat karyawan mengajukan cuti baru,
     * agar cuti yang masih pending tidak bisa di-double-book.
     *
     * Contoh: quota=10, ada pending cuti 8 hari → user hanya boleh
     * ajukan cuti baru maksimal 2 hari lagi (bukan 10 hari lagi).
     *
     * @param Employee $employee
     * @param Carbon   $now
     * @param int|null $excludeId ID leave request yang dikecualikan (untuk edit)
     * @return int Total hari cuti pending + approved dalam periode ini
     */
    public static function committedDays(Employee $employee, Carbon $now, ?int $excludeId = null): int
    {
        return self::countDays($employee, $now, ['pending', 'approved'], $excludeId);
    }

    /**
     * Menghitung sisa kuota cuti yang masih bisa diajukan.
     * Menggunakan committedDays (pending + approved) agar tidak bisa double-book.
     *
     * @param Employee $employee
     * @param Carbon   $now
     * @param int|null $excludeId ID leave request yang dikecualikan
     * @return int Sisa hari kuota yang bisa diajukan (tidak bisa negatif)
     */
    public static function remainingDays(Employee $employee, Carbon $now, ?int $excludeId = null): int
    {
        $quota     = self::quotaDays($employee);
        $committed = self::committedDays($employee, $now, $excludeId);
        return max(0, $quota - $committed);
    }

    /**
     * Mengambil jumlah hari kuota cuti tahunan dari setting or custom employee quota.
     *
     * @param Employee|null $employee
     * @return int Jumlah hari kuota (default: 12)
     */
    public static function quotaDays(?Employee $employee = null): int
    {
        if ($employee && $employee->custom_leave_quota !== null) {
            return (int) $employee->custom_leave_quota;
        }
        return (int) Setting::get('annual_leave_quota_days', '12');
    }

    /**
     * Menghasilkan array lengkap info kuota untuk satu karyawan.
     * Berguna untuk response API.
     *
     * - used      : hari cuti yang sudah DISETUJUI (approved)
     * - pending   : hari cuti yang MENUNGGU persetujuan
     * - remaining : sisa kuota yang masih bisa diajukan (quota - committed)
     *
     * @param Employee $employee
     * @param Carbon   $now
     * @return array
     */
    public static function quotaInfo(Employee $employee, Carbon $now): array
    {
        $quota       = self::quotaDays($employee);
        $used        = self::usedDays($employee, $now);
        $committed   = self::committedDays($employee, $now);
        $pending     = max(0, $committed - $used);
        $remaining   = max(0, $quota - $committed);
        $periodStart = self::currentPeriodStart($now);

        return [
            'quota'        => $quota,
            'used'         => $used,        // approved saja (untuk tampilan)
            'pending'      => $pending,     // pending (belum diapprove)
            'remaining'    => $remaining,   // sisa yang masih bisa diajukan
            'period_start' => $periodStart->toDateString(),
            'period_label' => $periodStart->locale('id')->isoFormat('D MMMM YYYY') . ' – ' . $periodStart->copy()->addYear()->subDay()->locale('id')->isoFormat('D MMMM YYYY'),
        ];
    }

    /**
     * Menghitung info kuota cuti tahunan secara massal (batched) untuk banyak karyawan sekaligus
     * tanpa kueri N+1. Hasil kalkulasi identik dengan quotaInfo(), ditambah ringkasan
     * hari sakit & cuti khusus pada periode berjalan.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, mixed>> Terindeks berdasarkan employee->id
     */
    public static function bulkQuotaInfo(Collection $employees, Carbon $now): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $periodStart = self::currentPeriodStart($now);
        $periodStartStr = $periodStart->toDateString();
        $periodLabel = $periodStart->copy()->locale('id')->isoFormat('D MMMM YYYY')
            . ' – '
            . $periodStart->copy()->addYear()->subDay()->locale('id')->isoFormat('D MMMM YYYY');
        $defaultQuota = (int) Setting::get('annual_leave_quota_days', '12');

        $holidayDates = Holiday::pluck('date')
            ->filter()
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->flip()
            ->all();

        $departments = Department::get(['id', 'name', 'count_sunday_in_leave']);
        $deptSundayById = [];
        $deptSundayByName = [];
        foreach ($departments as $dept) {
            $deptSundayById[$dept->id] = (bool) $dept->count_sunday_in_leave;
            $deptSundayByName[$dept->name] = (bool) $dept->count_sunday_in_leave;
        }

        $employeeIds = $employees->pluck('id')->all();
        $leaveRequestsByEmp = LeaveRequest::whereIn('employee_id', $employeeIds)
            ->whereIn('type', ['cuti', 'izin', 'sakit', 'cuti_khusus'])
            ->whereIn('status', ['pending', 'approved'])
            ->where(function ($q) use ($periodStartStr) {
                $q->where('end_date', '>=', $periodStartStr)
                    ->orWhere('actual_end_date', '>=', $periodStartStr);
            })
            ->get()
            ->groupBy('employee_id');

        $countDaysWithCache = function (
            Carbon $start,
            Carbon $end,
            bool $isPj,
            bool $pjCountSundayWork,
            ?int $deptId,
            ?string $unitKerja
        ) use ($holidayDates, $deptSundayById, $deptSundayByName): int {
            if ($start->gt($end)) {
                return 0;
            }

            if ($isPj) {
                $countSunday = $pjCountSundayWork;
            } else {
                $countSunday = $deptId !== null
                    ? ($deptSundayById[$deptId] ?? false)
                    : ($unitKerja ? ($deptSundayByName[$unitKerja] ?? false) : false);
            }

            $days = 0;
            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                if (! $countSunday && ($date->isSunday() || isset($holidayDates[$date->toDateString()]))) {
                    continue;
                }
                $days++;
            }

            return $days;
        };

        $results = [];
        foreach ($employees as $emp) {
            $quota = $emp->custom_leave_quota !== null
                ? (int) $emp->custom_leave_quota
                : $defaultQuota;

            $user = $emp->user;
            $isPj = $user ? $user->isPjBagian() : false;
            $pjCountSunday = $user ? (bool) $user->count_sunday_work : false;

            $used = 0;
            $pending = 0;
            $sakitDays = 0;
            $cutiKhususDays = 0;

            foreach ($leaveRequestsByEmp->get($emp->id, collect()) as $lr) {
                $lrStart = Carbon::parse($lr->start_date);
                $effectiveStart = $lrStart->gte($periodStart) ? $lrStart : $periodStart->copy();
                $effectiveEnd = Carbon::parse($lr->effective_end_date ?? $lr->end_date);

                $days = $countDaysWithCache(
                    $effectiveStart,
                    $effectiveEnd,
                    $isPj,
                    $pjCountSunday,
                    $emp->department_id,
                    $lr->unit_kerja
                );

                if (in_array($lr->type, ['cuti', 'izin'], true)) {
                    if ($lr->status === 'approved') {
                        $used += $days;
                    } elseif ($lr->status === 'pending') {
                        $pending += $days;
                    }
                } elseif ($lr->type === 'sakit' && $lr->status === 'approved') {
                    $sakitDays += $days;
                } elseif ($lr->type === 'cuti_khusus' && $lr->status === 'approved') {
                    $cutiKhususDays += $days;
                }
            }

            $committed = $used + $pending;
            $remaining = max(0, $quota - $committed);

            $results[$emp->id] = [
                'quota' => $quota,
                'used' => $used,
                'pending' => $pending,
                'remaining' => $remaining,
                'period_start' => $periodStartStr,
                'period_label' => $periodLabel,
                'sakit_days' => $sakitDays,
                'cuti_khusus_days' => $cutiKhususDays,
            ];
        }

        return $results;
    }

    // ── Private Helper ────────────────────────────────────────────────────────

    /**
     * Menghitung total hari cuti dalam periode berjalan berdasarkan status tertentu.
     *
     * @param Employee $employee
     * @param Carbon   $now
     * @param array    $statuses Status yang dihitung (misal: ['approved'] atau ['pending','approved'])
     * @param int|null $excludeId ID yang dikecualikan dari perhitungan
     * @return int
     */
    private static function countDays(Employee $employee, Carbon $now, array $statuses, ?int $excludeId = null): int
    {
        $periodStart = self::currentPeriodStart($now);

        // PERHATIAN: Menghitung pengajuan tipe 'cuti' dan 'izin' dalam periode berjalan.
        $query = $employee->leaveRequests()
            ->with(['employee', 'employee.department'])
            ->whereIn('type', ['cuti', 'izin'])
            ->whereIn('status', $statuses)
            ->where(function($q) use ($periodStart) {
                $q->where('end_date', '>=', $periodStart->toDateString())
                  ->orWhere('actual_end_date', '>=', $periodStart->toDateString());
            });

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        $leaveRequests = $query->get();

        $total = 0;
        foreach ($leaveRequests as $lr) {
            $lrStart = Carbon::parse($lr->start_date);
            if ($lrStart->gte($periodStart)) {
                $total += $lr->days;
            } else {
                // Cuti yang dimulai sebelum periodStart tapi berakhir di dalam/setelah periodStart
                $effectiveStart = $periodStart->copy();
                $effectiveEnd   = Carbon::parse($lr->effective_end_date);
                $total += self::countLeaveDays($effectiveStart, $effectiveEnd, $employee, $lr->unit_kerja);
            }
        }

        return $total;
    }

    /**
     * Menghitung total hari kerja antara dua tanggal (inklusif).
     * Hari Minggu (Sunday) dikecualikan untuk unit reguler, namun dihitung untuk unit kerja 24 jam / shift.
     *
     * @param Carbon|string $startDate
     * @param Carbon|string $endDate
     * @param Employee|null $employee
     * @param string|null   $unitKerja
     * @return int
     */
    public static function countLeaveDays($startDate, $endDate, ?Employee $employee = null, ?string $unitKerja = null): int
    {
        if (!$startDate || !$endDate) return 0;
        $start = Carbon::parse($startDate);
        $end   = Carbon::parse($endDate);
        if ($start->gt($end)) return 0;

        $days = 0;
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            if (!self::isExcludedLeaveDate($date, $employee, $unitKerja)) {
                $days++;
            }
        }
        return $days;
    }

    /**
     * Kalender office mengecualikan Minggu dan tanggal merah dari hari cuti.
     * PJ Bagian selalu mengikuti kalender office walaupun unit asalnya 24 jam.
     */
    public static function isExcludedLeaveDate(Carbon $date, ?Employee $employee = null, ?string $unitKerja = null): bool
    {
        $countSunday = $employee?->shouldCountSundayInLeave() ?? false;

        // Fallback nama unit hanya dipakai untuk data lama tanpa relasi departemen.
        if (!$countSunday && (!$employee || !$employee->department_id) && $unitKerja) {
            $dept = \App\Models\Department::where('name', $unitKerja)->first();
            $countSunday = (bool) ($dept?->count_sunday_in_leave);
        }

        if ($countSunday) {
            return false;
        }

        if ($date->isSunday()) {
            return true;
        }

        return \App\Models\Holiday::whereDate('date', $date->toDateString())->exists();
    }

    /**
     * Menghitung total hari cuti tahunan (type='cuti', status pending+approved)
     * yang jatuh pada bulan kalender tertentu untuk karyawan tertentu.
     *
     * Digunakan untuk validasi batas maksimal 4 hari cuti per bulan kalender.
     * Setiap pengajuan yang rentang tanggalnya mencakup bulan tersebut akan
     * dihitung hanya untuk hari-hari yang jatuh di dalam bulan itu.
     *
     * @param Employee $employee   Karyawan yang dicek
     * @param int      $year       Tahun bulan yang dicek (contoh: 2026)
     * @param int      $month      Bulan yang dicek (1-12)
     * @param int|null $excludeId  ID leave request yang dikecualikan (untuk re-checking)
     * @return int Total hari cuti committed (pending+approved) dalam bulan tersebut
     */
    public static function committedDaysInMonth(Employee $employee, int $year, int $month, ?int $excludeId = null): int
    {
        $monthStart = Carbon::create($year, $month, 1, 0, 0, 0)->toDateString();
        $monthEnd   = Carbon::create($year, $month, 1, 0, 0, 0)->endOfMonth()->toDateString();

        $query = $employee->leaveRequests()
            ->where('type', 'cuti')
            ->whereIn('status', ['pending', 'approved'])
            // Hanya ambil request yang rentangnya menyentuh bulan ini
            ->where('start_date', '<=', $monthEnd)
            ->where('end_date',   '>=', $monthStart);

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        $leaveRequests = $query->get();

        $total = 0;
        foreach ($leaveRequests as $lr) {
            // Hitung overlap antara rentang leave request dengan bulan ini
            $lrStart     = Carbon::parse(max($lr->start_date->toDateString(), $monthStart));
            $lrEnd       = Carbon::parse(min($lr->end_date->toDateString(),   $monthEnd));
            $daysInMonth = self::countLeaveDays($lrStart, $lrEnd, $employee, $lr->unit_kerja);
            $total += max(0, $daysInMonth);
        }

        return $total;
    }
}

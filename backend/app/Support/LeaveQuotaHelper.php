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
 * Tipe 'cuti' dan 'izin' diperhitungkan dalam kuota tahunan.
 * Sakit dan cuti khusus dicatat terpisah.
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

        $reset = self::resetDate($now->year, $month, $day);
        return $now->gte($reset) ? $reset : self::resetDate($now->year - 1, $month, $day);
    }

    private static function resetDate(int $year, int $month, int $day): Carbon
    {
        $date = Carbon::createMidnightDate($year, $month, 1);
        return $date->day(min($day, $date->daysInMonth));
    }

    public static function nextReset(Carbon $periodStart): Carbon
    {
        return self::resetDate($periodStart->year + 1, $periodStart->month, (int) Setting::get('leave_reset_day', '1'));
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
        return self::quotaInfo($employee, $now)['used'];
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
        $info = self::bulkQuotaInfo(collect([$employee]), $now, excludeId: $excludeId)[$employee->id];
        return $info['used'] + $info['pending'];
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
        $info = self::bulkQuotaInfo(collect([$employee]), $now)[$employee->id];
        unset($info['sakit_days'], $info['cuti_khusus_days']);
        return $info;
    }

    /**
     * Menghitung info kuota cuti tahunan secara massal (batched) untuk banyak karyawan sekaligus
     * tanpa kueri N+1. Hasil kalkulasi identik dengan quotaInfo(), ditambah ringkasan
     * hari sakit & cuti khusus pada periode berjalan.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, mixed>> Terindeks berdasarkan employee->id
     */
    public static function bulkQuotaInfo(Collection $employees, Carbon $now, ?array $calendar = null, ?int $excludeId = null): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $periodStart = self::currentPeriodStart($now);
        $periodStartStr = $periodStart->toDateString();
        $periodEnd = self::nextReset($periodStart)->subDay();
        $periodLabel = $periodStart->copy()->locale('id')->isoFormat('D MMMM YYYY')
            . ' – '
            . $periodEnd->copy()->locale('id')->isoFormat('D MMMM YYYY');
        $defaultQuota = (int) Setting::get('annual_leave_quota_days', '12');

        $holidayDates = $calendar ?? self::holidayCalendar($employees->pluck('id')->all());
        $deptSundayByName = Department::pluck('count_sunday_in_leave', 'name')->all();

        $employeeIds = $employees->pluck('id')->all();
        $leaveRequestsByEmp = LeaveRequest::whereIn('employee_id', $employeeIds)
            ->whereIn('type', ['cuti', 'izin', 'sakit', 'cuti_khusus'])
            ->whereDate('start_date', '<=', $periodEnd)
            ->when($excludeId !== null, fn ($q) => $q->where('id', '!=', $excludeId))
            ->whereIn('status', ['pending', 'approved'])
            ->where(function ($q) use ($periodStartStr) {
                $q->where('end_date', '>=', $periodStartStr)
                    ->orWhere('actual_end_date', '>=', $periodStartStr);
            })
            ->get()
            ->groupBy('employee_id');

        $results = [];
        foreach ($employees as $emp) {
            $quota = $emp->custom_leave_quota !== null
                ? (int) $emp->custom_leave_quota
                : $defaultQuota;

            $used = 0;
            $pending = 0;
            $sakitDays = 0;
            $cutiKhususDays = 0;

            foreach ($leaveRequestsByEmp->get($emp->id, collect()) as $lr) {
                $lrStart = Carbon::parse($lr->start_date);
                $effectiveStart = $lrStart->gte($periodStart) ? $lrStart : $periodStart->copy();
                $effectiveEnd = Carbon::parse($lr->effective_end_date ?? $lr->end_date);

                $days = count(self::effectiveDates(
                    $effectiveStart, $effectiveEnd->min($periodEnd), $emp, $lr->unit_kerja,
                    $holidayDates, $deptSundayByName
                ));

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
                'period_end' => $periodEnd->toDateString(),
                'period_label' => $periodLabel,
                'sakit_days' => $sakitDays,
                'cuti_khusus_days' => $cutiKhususDays,
            ];
        }

        return $results;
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
        return count(self::effectiveDates($startDate, $endDate, $employee, $unitKerja));
    }

    /** Tanggal mengikuti Kalender Libur RSUCL, terlepas dari nama acara. */
    public static function holidayCalendar(array $employeeIds): array
    {
        $calendar = ['holidays' => [], 'assigned' => []];
        $holidays = Holiday::with(['holidayWorkAssignments' => fn ($q) => $q->whereIn('employee_id', $employeeIds)])
            ->get(['id', 'date']);
        foreach ($holidays as $holiday) {
            $date = $holiday->date->toDateString();
            $calendar['holidays'][$date] = true;
            foreach ($holiday->holidayWorkAssignments as $assignment) {
                $calendar['assigned'][$assignment->employee_id][$date] = true;
            }
        }
        return $calendar;
    }

    public static function personalCalendar(Employee $employee): array
    {
        $calendar = self::holidayCalendar([$employee->id]);
        return [
            'count_all_dates' => $employee->shouldCountSundayInLeave(),
            'holiday_dates' => array_keys($calendar['holidays']),
            'assigned_dates' => array_keys($calendar['assigned'][$employee->id] ?? []),
        ];
    }

    /** Tanggal efektif inklusif. Kalender dapat dimuat sekali untuk seluruh pegawai. */
    public static function effectiveDates($startDate, $endDate, ?Employee $employee = null,
        ?string $unitKerja = null, ?array $holidays = null, ?array $departments = null): array
    {
        if (!$startDate || !$endDate) return [];
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();
        if ($start->gt($end)) return [];

        $countAll = $employee?->shouldCountSundayInLeave() ?? false;
        if (!$employee?->department_id && !$employee?->user?->isPjBagian() && $unitKerja) {
            $departments ??= Department::pluck('count_sunday_in_leave', 'name')->all();
            $countAll = (bool) ($departments[$unitKerja] ?? false);
        }
        $holidays ??= self::holidayCalendar($employee ? [$employee->id] : []);
        $assigned = $holidays['assigned'][$employee?->id] ?? [];
        $dates = [];
        for ($day = $start; $day->lte($end); $day->addDay()) {
            $key = $day->toDateString();
            if ($countAll || isset($assigned[$key]) || (!$day->isSunday() && !isset($holidays['holidays'][$key]))) {
                $dates[] = $key;
            }
        }
        return $dates;
    }

    /** Periksa setiap periode secara terpisah untuk pengajuan lintas tanggal reset. */
    public static function quotaError(Employee $employee, Carbon $start, Carbon $end,
        ?string $unitKerja = null, bool $approval = false): ?string
    {
        for ($cursor = $start->copy(); $cursor->lte($end); $cursor = $reset) {
            $period = self::currentPeriodStart($cursor);
            $reset = self::nextReset($period);
            $days = self::countLeaveDays($cursor, $end->min($reset->copy()->subDay()), $employee, $unitKerja);
            if (!$days) continue;
            $remaining = $approval
                ? max(0, self::quotaDays($employee) - self::usedDays($employee, $period))
                : self::remainingDays($employee, $period);
            if ($days > $remaining) {
                return "Sisa kuota cuti periode mulai {$period->format('d/m/Y')} hanya {$remaining} hari. Pengajuan membutuhkan {$days} hari pada periode ini.";
            }
        }
        return null;
    }

    public static function isExcludedLeaveDate(Carbon $date, ?Employee $employee = null, ?string $unitKerja = null): bool
    {
        return self::effectiveDates($date, $date, $employee, $unitKerja) === [];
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
            ->whereDate('start_date', '<=', $monthEnd)
            ->whereDate('end_date', '>=', $monthStart);

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        $leaveRequests = $query->get();

        $total = 0;
        foreach ($leaveRequests as $lr) {
            // Hitung overlap antara rentang leave request dengan bulan ini
            $lrStart     = Carbon::parse(max($lr->start_date->toDateString(), $monthStart));
            $lrEnd       = Carbon::parse(min($lr->effective_end_date->toDateString(), $monthEnd));
            $daysInMonth = self::countLeaveDays($lrStart, $lrEnd, $employee, $lr->unit_kerja);
            $total += max(0, $daysInMonth);
        }

        return $total;
    }
}

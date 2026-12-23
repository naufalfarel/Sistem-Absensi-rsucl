<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Department;
use App\Exports\VehicleExport;
use App\Exports\SocialMediaExport;
use App\Exports\FaskesExport;
use App\Exports\EmployeeExport;
use App\Exports\EmployeePhotoExport;
use App\Exports\EmployeePhotoZipArchive;
use App\Services\AbsenceReconciliationService;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Http\Request;

/**
 * Class ReportController
 * 
 * Mengolah dan menghasilkan data statistik absensi karyawan untuk dashboard admin,
 * grafik perkembangan kehadiran mingguan/bulanan, serta rekapitulasi laporan bulanan.
 */
class ReportController extends Controller
{
    /**
     * GET /api/reports/summary
     * 
     * Mengambil data statistik absensi lengkap untuk dashboard administrator.
     * Mengkalkulasi tren kehadiran, status hari ini, diagram lingkaran komposisi absensi,
     * grafik absensi 7 hari terakhir, keterlambatan per hari dalam seminggu, dan breakdown departemen.
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function summary(Request $request, AbsenceReconciliationService $absenceService)
    {
        $absenceService->reconcileOutstanding();
        $absenceService->reconcileDate(today('Asia/Jakarta'));

        $today     = today('Asia/Jakarta')->toDateString();
        $month     = max(1, min(12, (int)$request->query('month', now('Asia/Jakarta')->month)));
        $year      = max(2020, min(2100, (int)$request->query('year', now('Asia/Jakarta')->year)));
        $totalEmp  = Employee::where('status', 'active')->count();

        // ── 1. Data absensi hari ini ──
        $todayAtts = Attendance::whereDate('date', $today)->get();
        $todayHadir = $todayAtts->where('status', 'hadir')->count();
        $todayTelat = $todayAtts->where('status', 'telat')->count();

        $todayCuti = LeaveRequest::where('status', 'approved')
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today)
            ->count();

        $todayPresentTotal = $todayHadir + $todayTelat + $todayCuti;
        $todayAlpha = Attendance::whereDate('date', today('Asia/Jakarta')->toDateString())->where('status', 'alpha')->count();

        // ── 2. Data absensi bulan berjalan & bulan lalu (Direct SQL Aggregates) ──
        $monthHadir = Attendance::whereMonth('date', $month)->whereYear('date', $year)->where('status', 'hadir')->count();
        $monthTelat = Attendance::whereMonth('date', $month)->whereYear('date', $year)->where('status', 'telat')->count();
        $monthAlpha = Attendance::whereMonth('date', $month)->whereYear('date', $year)->where('status', 'alpha')->count();
        $monthCuti  = LeaveRequest::where('status', 'approved')
            ->where(function($q) use ($month, $year) {
                $q->whereMonth('start_date', $month)->whereYear('start_date', $year);
            })->count();

        $prevMonthDate = \Carbon\Carbon::create($year, $month, 1)->subMonth();
        $prevMonth     = $prevMonthDate->month;
        $prevYear      = $prevMonthDate->year;

        $prevMonthHadir = Attendance::whereMonth('date', $prevMonth)->whereYear('date', $prevYear)->where('status', 'hadir')->count();
        $prevMonthTelat = Attendance::whereMonth('date', $prevMonth)->whereYear('date', $prevYear)->where('status', 'telat')->count();
        $prevMonthAlpha = Attendance::whereMonth('date', $prevMonth)->whereYear('date', $prevYear)->where('status', 'alpha')->count();
        $prevMonthCuti  = LeaveRequest::where('status', 'approved')
            ->where(function($q) use ($prevMonth, $prevYear) {
                $q->whereMonth('start_date', $prevMonth)->whereYear('start_date', $prevYear);
            })->count();

        // Hitung persentase tren kehadiran
        $totThisMonth  = $monthHadir + $monthTelat + $monthAlpha + $monthCuti;
        $rateThisMonth = $totThisMonth > 0 ? (($monthHadir + $monthTelat) / $totThisMonth) * 100 : 0;

        $totPrevMonth  = $prevMonthHadir + $prevMonthTelat + $prevMonthAlpha + $prevMonthCuti;
        $ratePrevMonth = $totPrevMonth > 0 ? (($prevMonthHadir + $prevMonthTelat) / $totPrevMonth) * 100 : 0;

        $presenceTrend = round($rateThisMonth - $ratePrevMonth);
        $lateTrend     = $monthTelat - $prevMonthTelat;
        $alphaTrend    = $monthAlpha - $prevMonthAlpha;
        $cutiTrend     = $monthCuti - $prevMonthCuti;

        // Hitung pengajuan cuti yang butuh persetujuan
        $pendingLeave = LeaveRequest::where('pj_status', 'approved')->where('status', 'pending')->count();

        // ── Statistik Pulang Cepat & Lembur ──
        $earlyCheckoutQuery = Attendance::whereMonth('date', $month)->whereYear('date', $year)
            ->where('is_early_checkout', true);
        $earlyTotal    = (clone $earlyCheckoutQuery)->count();
        $earlyPending  = (clone $earlyCheckoutQuery)->where('early_checkout_status', 'pending')->count();
        $earlyApproved = (clone $earlyCheckoutQuery)->where('early_checkout_status', 'approved')->count();
        $earlyRejected = (clone $earlyCheckoutQuery)->where('early_checkout_status', 'rejected')->count();

        $approvedOvertimeRequests = \App\Models\OvertimeRequest::whereMonth('date', $month)
            ->whereYear('date', $year)
            ->where('status', 'approved')
            ->get();
        $overtimeTotalIncidents = $approvedOvertimeRequests->count();
        $overtimeTotalMinutes   = 0;
        foreach ($approvedOvertimeRequests as $req) {
            if ($req->start_time && $req->end_time) {
                try {
                    $start = \Carbon\Carbon::parse($req->start_time);
                    $end = \Carbon\Carbon::parse($req->end_time);
                    if ($end->lessThan($start)) {
                        $end->addDay();
                    }
                    $overtimeTotalMinutes += (int) $end->diffInMinutes($start);
                } catch (\Exception $e) {
                    // Ignore parse error
                }
            } else {
                $reqDateStr = $req->date instanceof \Carbon\Carbon ? $req->date->toDateString() : (string) $req->date;
                $att = Attendance::where('employee_id', $req->employee_id)
                    ->whereDate('date', $reqDateStr)
                    ->first();
                if ($att) {
                    $overtimeTotalMinutes += $att->overtime_minutes ?? 0;
                }
            }
        }

        // Holiday Work Summary
        $holidayWorkRecords = Attendance::whereMonth('date', $month)->whereYear('date', $year)
            ->where('is_holiday_work', true)->get();
        $holidayWorkTotal = $holidayWorkRecords->count();

        // ── 3. Data grafik absensi harian (7 hari terakhir) ──
        $isCurrentMonth = ($month === (int)now('Asia/Jakarta')->month && $year === (int)now('Asia/Jakarta')->year);
        $chartEndDate   = $isCurrentMonth
            ? now('Asia/Jakarta')
            : \Carbon\Carbon::create($year, $month, 1)->endOfMonth();

        $dailyData = [];
        for ($i = 6; $i >= 0; $i--) {
            $dateCarbon = $chartEndDate->copy()->subDays($i)->startOfDay();
            $date       = $dateCarbon->toDateString();

            $hadirCount = Attendance::whereDate('date', $date)->whereIn('status', ['hadir', 'telat'])->count();
            $alphaCount = Attendance::whereDate('date', $date)->where('status', 'alpha')->count();

            $dailyData[] = [
                'date'  => $date,
                'label' => $dateCarbon->locale('id')->isoFormat('ddd D/M'),
                'hadir' => $hadirCount,
                'alpha' => $alphaCount,
            ];
        }

        // ── 4. Tren bulanan (7 bulan) ──
        $monthlyTrend = [];
        $selectedDate = \Carbon\Carbon::create($year, $month, 1);
        for ($i = 6; $i >= 0; $i--) {
            $monthDate = $selectedDate->copy()->subMonths($i);
            $mNum   = $monthDate->month;
            $yNum   = $monthDate->year;
            $mLabel = $monthDate->locale('id')->isoFormat('MMM Y');

            $mH = Attendance::whereMonth('date', $mNum)->whereYear('date', $yNum)->where('status', 'hadir')->count();
            $mT = Attendance::whereMonth('date', $mNum)->whereYear('date', $yNum)->where('status', 'telat')->count();
            $mA = Attendance::whereMonth('date', $mNum)->whereYear('date', $yNum)->where('status', 'alpha')->count();
            $mC = LeaveRequest::where('status', 'approved')
                ->where(function($q) use ($mNum, $yNum) {
                    $q->whereMonth('start_date', $mNum)->whereYear('start_date', $yNum);
                })->count();

            $monthlyTrend[] = [
                'bulan'     => $mLabel,
                'hadir'     => $mH,
                'terlambat' => $mT,
                'alpha'     => $mA,
                'cuti'      => $mC
            ];
        }

        // ── 5. Persentase komposisi status absensi ──
        $tot = $monthHadir + $monthTelat + $monthAlpha + $monthCuti;
        $hadirPct = $tot > 0 ? round(($monthHadir / $tot) * 100) : 0;
        $telatPct = $tot > 0 ? round(($monthTelat / $tot) * 100) : 0;
        $alphaPct = $tot > 0 ? round(($monthAlpha / $tot) * 100) : 0;
        $cutiPct  = $tot > 0 ? round(($monthCuti / $tot) * 100) : 0;

        $composition = [
            ['name' => 'Hadir', 'value' => $hadirPct, 'color' => '#16A34A'],
            ['name' => 'Terlambat', 'value' => $telatPct, 'color' => '#FBBF24'],
            ['name' => 'Alpha', 'value' => $alphaPct, 'color' => '#F87171'],
            ['name' => 'Cuti/Izin', 'value' => $cutiPct, 'color' => '#A78BFA']
        ];

        // ── 6. Keterlambatan per minggu ──
        $weeklyLate = [];
        $monthStart = \Carbon\Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd   = \Carbon\Carbon::create($year, $month, 1)->endOfMonth()->endOfDay();
        $weekNum    = 1;
        $weekCursor = $monthStart->copy()->startOfWeek(\Carbon\Carbon::MONDAY);
        while ($weekCursor->lte($monthEnd) && $weekNum <= 6) {
            $weekStart = $weekCursor->copy();
            $weekEnd   = $weekCursor->copy()->endOfWeek(\Carbon\Carbon::SUNDAY);
            $effectiveStart = $weekStart->lt($monthStart) ? $monthStart->copy() : $weekStart->copy();
            $effectiveEnd   = $weekEnd->gt($monthEnd) ? $monthEnd->copy() : $weekEnd->copy();

            $count = Attendance::whereBetween('date', [$effectiveStart->toDateString(), $effectiveEnd->toDateString()])
                ->where('status', 'telat')
                ->count();

            $weeklyLate[] = [
                'hari'  => 'Mg ' . $weekNum,
                'count' => $count,
            ];
            $weekCursor->addWeek();
            $weekNum++;
        }

        // ── 7. Tingkat kehadiran per Unit Kerja ──
        $deptList = Department::with('employees')->get();
        $deptData = [];
        foreach ($deptList as $dept) {
            $empIds = $dept->employees->pluck('id');
            $actual = Attendance::whereIn('employee_id', $empIds)
                ->whereMonth('date', $month)
                ->whereYear('date', $year)
                ->whereIn('status', ['hadir', 'telat'])
                ->count();
            $totalAtts = Attendance::whereIn('employee_id', $empIds)
                ->whereMonth('date', $month)
                ->whereYear('date', $year)
                ->count();

            $percent = $totalAtts > 0 ? round(($actual / $totalAtts) * 100) : 0;
            $deptData[] = [
                'dept'   => $dept->name,
                'persen' => min(100, $percent)
            ];
        }

        // ── 8. Rangking Kedisiplinan ──
        $todayDate = today('Asia/Jakarta')->toDateString();
        $dailyRankingRecords = Attendance::whereDate('date', $todayDate)
            ->where('status', 'hadir')
            ->whereNotNull('check_in')
            ->with(['employee.user', 'employee.department', 'schedule'])
            ->get();

        $dailySorted = $dailyRankingRecords->map(function($att) {
            $startTimeStr = ($att->schedule?->start_time ?: '08:30:00');
            $dateStr = $att->date instanceof \Carbon\Carbon ? $att->date->toDateString() : (string) $att->date;
            $windowOpen = \Carbon\Carbon::parse($dateStr . ' ' . $startTimeStr)->subMinutes(150);
            $checkIn = \Carbon\Carbon::parse($dateStr . ' ' . $att->check_in);
            
            // diffInMinutes(false) gives windowOpen - checkIn (e.g. 06:00 - 06:05 = -5)
            // multiply by -1 to get positive delay minutes after window opens
            $delay = $checkIn->diffInMinutes($windowOpen, false) * -1;
            
            $att->delay_minutes = $delay;
            return $att;
        })->sortBy('delay_minutes')->take(10)->values();

        $dailyDiligenceRanking = [];
        $rankIdx = 1;
        foreach ($dailySorted as $rec) {
            $dailyDiligenceRanking[] = [
                'rank'        => $rankIdx++,
                'employee_id' => $rec->employee_id,
                'name'        => $rec->employee?->user?->name ?? 'Karyawan',
                'department'  => $rec->employee?->department?->name ?? 'Umum',
                'check_in'    => $rec->check_in ? substr($rec->check_in, 0, 5) : '--:--',
            ];
        }

        // Rangking Bulanan
        $rankAtts = Attendance::whereMonth('date', $month)
            ->whereYear('date', $year)
            ->with(['employee.user', 'employee.department', 'schedule'])
            ->get()
            ->groupBy('employee_id');

        $monthlyDiligenceRanking = [];
        foreach ($rankAtts as $empId => $empRecords) {
            $hadirCount = $empRecords->where('status', 'hadir')->count();
            $telatCount = $empRecords->where('status', 'telat')->count();
            $alphaCount = $empRecords->where('status', 'alpha')->count();
            $activeDays = $hadirCount + $telatCount;
            $punctualityRate = $activeDays > 0 ? round(($hadirCount / $activeDays) * 100) : 0;

            // Hitung rata-rata keterlambatan dari jam buka absensi (untuk tie-breaker)
            $totalDelay = 0;
            $hadirRecords = $empRecords->where('status', 'hadir')->whereNotNull('check_in');
            $hadirWithDelayCount = $hadirRecords->count();
            
            foreach ($hadirRecords as $att) {
                $startTimeStr = ($att->schedule?->start_time ?: '08:30:00');
                $dateStr = $att->date instanceof \Carbon\Carbon ? $att->date->toDateString() : (string) $att->date;
                $windowOpen = \Carbon\Carbon::parse($dateStr . ' ' . $startTimeStr)->subMinutes(150);
                $checkIn = \Carbon\Carbon::parse($dateStr . ' ' . $att->check_in);
                $delay = $checkIn->diffInMinutes($windowOpen, false) * -1;
                $totalDelay += $delay;
            }
            
            $avgDelay = $hadirWithDelayCount > 0 ? ($totalDelay / $hadirWithDelayCount) : 999999;

            if ($hadirCount > 0) {
                $firstRecord = $empRecords->first();
                $monthlyDiligenceRanking[] = [
                    'employee_id'      => $empId,
                    'name'             => $firstRecord->employee?->user?->name ?? 'Karyawan',
                    'department'       => $firstRecord->employee?->department?->name ?? 'Umum',
                    'hadir_count'      => $hadirCount,
                    'telat_count'      => $telatCount,
                    'alpha_count'      => $alphaCount,
                    'punctuality_rate' => $punctualityRate,
                    'avg_delay'        => $avgDelay,
                ];
            }
        }

        usort($monthlyDiligenceRanking, function($a, $b) {
            $hadirComp = $b['hadir_count'] <=> $a['hadir_count'];
            if ($hadirComp !== 0) return $hadirComp;
            
            $delayComp = $a['avg_delay'] <=> $b['avg_delay'];
            if ($delayComp !== 0) return $delayComp;

            $telatComp = $a['telat_count'] <=> $b['telat_count'];
            if ($telatComp !== 0) return $telatComp;
            
            return $a['alpha_count'] <=> $b['alpha_count'];
        });

        $monthlyDiligenceRanking = array_slice($monthlyDiligenceRanking, 0, 10);
        foreach ($monthlyDiligenceRanking as $idx => &$item) {
            $item['rank'] = $idx + 1;
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'diligence_ranking' => [
                    'daily'   => $dailyDiligenceRanking,
                    'monthly' => $monthlyDiligenceRanking,
                ],
                'total_employees'   => $totalEmp,
                'today' => [
                    'hadir'  => $todayHadir,
                    'telat'  => $todayTelat,
                    'alpha'  => $todayAlpha,
                    'cuti'   => $todayCuti,
                    'belum'  => max(0, $totalEmp - $todayPresentTotal),
                ],
                'this_month' => [
                    'hadir'  => $monthHadir,
                    'telat'  => $monthTelat,
                    'alpha'  => $monthAlpha,
                    'cuti'   => $monthCuti,
                ],
                'trends' => [
                    'presence' => $presenceTrend,
                    'late'     => $lateTrend,
                    'alpha'    => $alphaTrend,
                    'cuti'     => $cutiTrend,
                ],
                'pending_leave'     => $pendingLeave,
                'daily_chart'       => $dailyData,
                'monthly_trend'     => $monthlyTrend,
                'composition'       => $composition,
                'weekly_late'       => $weeklyLate,
                'dept_attendance'   => $deptData,
                'early_checkout_summary' => [
                    'total'    => $earlyTotal,
                    'pending'  => $earlyPending,
                    'approved' => $earlyApproved,
                    'rejected' => $earlyRejected,
                ],
                'overtime_summary' => [
                    'total_incidents' => $overtimeTotalIncidents,
                    'total_minutes'   => $overtimeTotalMinutes,
                ],
                'holiday_work_summary' => [
                    'total_days' => $holidayWorkTotal,
                ],
            ],
        ]);
    }

    /**
     * GET /api/reports/monthly-rekap
     * 
     * Menghasilkan rekapitulasi data absensi tabular bulanan per karyawan.
     * Output menyajikan akumulasi jumlah Hadir, Terlambat, Izin, Sakit, Cuti, Alpha, dan total durasi kerja (menit).
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function monthlyRekap(Request $request)
    {
        $validated = $request->validate([
            'month'     => 'nullable|integer|between:1,12',
            'year'      => 'nullable|integer|between:2020,2100',
            'date_from' => 'nullable|date_format:Y-m-d|required_with:date_to',
            'date_to'   => 'nullable|date_format:Y-m-d|required_with:date_from|after_or_equal:date_from',
        ]);

        // Rentang tanggal diprioritaskan. Parameter month/year tetap didukung agar
        // pemanggil lama tidak terputus.
        if (!empty($validated['date_from']) && !empty($validated['date_to'])) {
            $startDate = \Carbon\Carbon::createFromFormat('Y-m-d', $validated['date_from'], 'Asia/Jakarta')->startOfDay();
            $endDate = \Carbon\Carbon::createFromFormat('Y-m-d', $validated['date_to'], 'Asia/Jakarta')->endOfDay();
        } else {
            $month = (int)($validated['month'] ?? now('Asia/Jakarta')->month);
            $year = (int)($validated['year'] ?? now('Asia/Jakarta')->year);
            $startDate = \Carbon\Carbon::createFromDate($year, $month, 1, 'Asia/Jakarta')->startOfMonth();
            $endDate = $startDate->copy()->endOfMonth();
        }

        // Ambil data seluruh karyawan aktif
        $employees = Employee::with(['user', 'department'])
            ->where('status', 'active')
            ->get()
            ->sortBy(fn($emp) => ($emp->department?->name ?? 'Umum') . '_' . ($emp->user?->name ?? 'Karyawan'));

        $rangeStartStr = $startDate->toDateString();
        $rangeEndStr   = $endDate->toDateString();

        // Inisialisasi akumulator per karyawan agar agregasi bulanan hemat memori
        $statsByEmployee = [];
        foreach ($employees as $emp) {
            $statsByEmployee[$emp->id] = [
                'hadir' => 0,
                'telat' => 0,
                'izin'  => 0,
                'sakit' => 0,
                'cuti'  => 0,
                'alpha' => 0,
                'duration_min' => 0,
                'early_checkout_count' => 0,
                'holiday_work_days' => 0,
                'overtime_by_date' => [],
            ];
        }

        // Generator absensi bekerja per bulan dalam mode ringkas, lalu diagregasi langsung ke rentang pilihan admin.
        for ($cursor = $startDate->copy()->startOfMonth(); $cursor->lte($endDate); $cursor->addMonth()) {
            $monthRecords = Attendance::getMonthlyReportData($cursor->month, $cursor->year, null, true);

            foreach ($monthRecords as $r) {
                $empId = (int) ($r['employee_id'] ?? 0);
                if (!isset($statsByEmployee[$empId])) {
                    continue;
                }

                $dateStr = $r['date'] instanceof \Carbon\Carbon
                    ? $r['date']->toDateString()
                    : (string) ($r['date'] ?? '');

                if ($dateStr < $rangeStartStr || $dateStr > $rangeEndStr) {
                    continue;
                }

                $status = $r['status'] ?? '';
                if (isset($statsByEmployee[$empId][$status])) {
                    $statsByEmployee[$empId][$status]++;
                }

                if (isset($r['duration_min']) && $r['duration_min'] !== null) {
                    $statsByEmployee[$empId]['duration_min'] += (int) $r['duration_min'];
                }

                if (!empty($r['is_early_checkout'])) {
                    $statsByEmployee[$empId]['early_checkout_count']++;
                }

                if (!empty($r['is_holiday_work'])) {
                    $statsByEmployee[$empId]['holiday_work_days']++;
                }

                if (!isset($statsByEmployee[$empId]['overtime_by_date'][$dateStr]) && isset($r['overtime_minutes'])) {
                    $statsByEmployee[$empId]['overtime_by_date'][$dateStr] = (int) $r['overtime_minutes'];
                }
            }

            unset($monthRecords);
        }

        // Pre-fetch overtime requests sekaligus (menghindari N+1 query)
        $approvedReqsByEmp = \App\Models\OvertimeRequest::whereDate('date', '>=', $rangeStartStr)
            ->whereDate('date', '<=', $rangeEndStr)
            ->where('status', 'approved')
            ->get()
            ->groupBy('employee_id');

        $rekap = [];
        foreach ($employees as $emp) {
            $stats = $statsByEmployee[$emp->id];

            // Hitung overtime minutes dari OvertimeRequest approved
            $approvedReqs = $approvedReqsByEmp->get($emp->id, collect());
            $overtimeMinutes = 0;
            foreach ($approvedReqs as $req) {
                if ($req->start_time && $req->end_time) {
                    try {
                        $start = \Carbon\Carbon::parse($req->start_time, 'Asia/Jakarta');
                        $end = \Carbon\Carbon::parse($req->end_time, 'Asia/Jakarta');
                        if ($end->lessThan($start)) {
                            $end->addDay();
                        }
                        $overtimeMinutes += (int) $start->diffInMinutes($end, true);
                    } catch (\Throwable $e) {
                        // Abaikan jika format waktu lembur tidak valid
                    }
                } else {
                    $reqDateStr = $req->date instanceof \Carbon\Carbon ? $req->date->toDateString() : substr((string) $req->date, 0, 10);
                    $overtimeMinutes += (int) ($stats['overtime_by_date'][$reqDateStr] ?? 0);
                }
            }

            $rekap[] = [
                'nik_ktp'             => $emp->nik_ktp,
                'name'                => $emp->user?->name ?? 'Karyawan',
                'department'          => $emp->department?->name ?? 'Umum',
                'hadir'               => $stats['hadir'],
                'telat'               => $stats['telat'],
                'izin'                => $stats['izin'],
                'sakit'               => $stats['sakit'],
                'cuti'                => $stats['cuti'],
                'alpha'               => $stats['alpha'],
                'duration_min'        => $stats['duration_min'],
                // ── Pulang Cepat & Lembur ──
                'early_checkout_count'=> $stats['early_checkout_count'],
                'overtime_minutes'    => $overtimeMinutes,
                'holiday_work_days'   => $stats['holiday_work_days'],
            ];
        }

        return response()->json([
            'success' => true,
            'data'    => $rekap,
        ]);
    }

    /**
     * GET /api/reports/vehicles/export
     *
     * Mengekspor data plat nomor kendaraan seluruh pegawai aktif/tidak aktif ke file Excel (.xlsx).
     *
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function exportVehicles()
    {
        return Excel::download(new VehicleExport, 'Data_Kendaraan_Pegawai_RSUCL.xlsx');
    }

    /**
     * Mengekspor data induk pegawai beserta NIP sesuai urutan tanggal masuk.
     */
    public function exportEmployees(Request $request)
    {
        $validated = $request->validate([
            'department_id' => 'nullable|integer|exists:departments,id',
        ]);

        return Excel::download(
            new EmployeeExport($validated['department_id'] ?? null),
            'Data_Induk_Pegawai_dan_NIP_RSUCL.xlsx',
        );
    }

    /**
     * GET /api/reports/employee-photos/export
     *
     * Mengekspor rekap foto profil pegawai aktif & PJ Bagian terpisah per tab/sheet unit kerja.
     */
    public function exportEmployeePhotos(Request $request)
    {
        $validated = $request->validate([
            'department_id' => 'nullable|integer|exists:departments,id',
        ]);

        $departmentId = isset($validated['department_id']) ? (int) $validated['department_id'] : null;
        $export = new EmployeePhotoExport($departmentId);

        try {
            return Excel::download($export, 'Rekap_Foto_Pegawai_RSUCL.xlsx');
        } finally {
            $export->cleanupTempFiles();
        }
    }

    /**
     * GET /api/reports/employee-photos/export-zip
     *
     * Mengekspor arsip ZIP foto profil resolusi penuh (terorganisir per folder unit kerja
     * beserta file Excel indeks) untuk keperluan cetak ID Card.
     */
    public function exportEmployeePhotoZip(Request $request)
    {
        $validated = $request->validate([
            'department_id' => 'nullable|integer|exists:departments,id',
        ]);

        $departmentId = isset($validated['department_id']) ? (int) $validated['department_id'] : null;
        return response()->streamDownload(
            fn () => (new EmployeePhotoZipArchive)->stream($departmentId),
            'Foto_ID_Card_Pegawai_RSUCL.zip',
            [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'private, no-store, no-transform',
                'X-Accel-Buffering' => 'no',
            ]
        );
    }

    /**
     * GET /api/reports/social-media/export
     *
     * Mengekspor data media sosial seluruh pegawai ke file Excel (.xlsx).
     *
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function exportSocialMedia()
    {
        return Excel::download(new SocialMediaExport, 'Data_Media_Sosial_Pegawai_RSUCL.xlsx');
    }

    /**
     * Mengekspor data fasilitas kesehatan seluruh pegawai ke file Excel (.xlsx).
     */
    public function exportFaskes()
    {
        return Excel::download(new FaskesExport, 'Data_Faskes_Pegawai_RSUCL.xlsx');
    }

    /**
     * GET /api/reports/lateness
     * 
     * Menghasilkan laporan keterlambatan dan kalkulasi potongan Rupiah per pegawai.
     * Tarif potongan per menit dibaca secara dinamis dari tabel settings (key: late_fee_per_minute).
     * Optimized: Langsung query absensi terlambat di bulan tersebut tanpa looping synthetic berat.
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function latenessRekap(Request $request)
    {
        $month = max(1, min(12, (int)$request->query('month', now('Asia/Jakarta')->month)));
        $year  = max(2020, min(2100, (int)$request->query('year', now('Asia/Jakarta')->year)));
        $departmentFilter = $request->query('department', 'all');

        $ratePerMinute = (int) \App\Models\Setting::get('late_fee_per_minute', '500');

        $employeesQuery = Employee::with(['user', 'department', 'position', 'schedules'])
            ->where('status', 'active');

        if ($departmentFilter && $departmentFilter !== 'all') {
            if (is_numeric($departmentFilter)) {
                $employeesQuery->where('department_id', (int) $departmentFilter);
            } else {
                $employeesQuery->whereHas('department', function ($q) use ($departmentFilter) {
                    $q->where('name', $departmentFilter);
                });
            }
        }

        $employees = $employeesQuery->get()
            ->sortBy(fn($emp) => ($emp->department?->name ?? 'Umum') . '_' . ($emp->user?->name ?? 'Karyawan'));

        // Query HANYA data absensi yang terlambat pada bulan & tahun tersebut (Langsung & Sangat Cepat)
        $corrected = \App\Models\AttendanceCorrection::where('status', 'approved')
            ->whereYear('work_date', $year)->whereMonth('work_date', $month)
            ->whereNotNull('attendance_id')->pluck('attendance_id')->flip();
        $lateAttendances = Attendance::with(['schedule'])
            ->whereYear('date', $year)
            ->whereMonth('date', $month)
            ->where(function ($q) {
                $q->where('status', 'telat')
                  ->orWhere('checkin_punctuality', 'terlambat');
            })
            ->get()
            ->groupBy('employee_id');

        $result = [];
        $grandTotalLateMinutes = 0;
        $grandTotalDeduction = 0;

        $dayMap = [0 => 'Minggu', 1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu'];

        foreach ($employees as $emp) {
            $empLateRecords = $lateAttendances->get($emp->id, collect());

            $details = [];
            $employeeLateMinutes = 0;

            foreach ($empLateRecords as $r) {
                $checkIn = $r->check_in;
                $dateStr = $r->date ? $r->date->toDateString() : null;
                if (!$dateStr) continue;

                $shiftName = $r->schedule?->name ?? 'Reguler';
                $shiftStartStr = ($r->schedule?->start_time ?: '08:30:00');

                // Fallback jika schedule pada record absensi null
                if (!$r->schedule && $emp->relationLoaded('schedules')) {
                    $dateCarbon = \Carbon\Carbon::parse($dateStr);
                    $dayName = $dayMap[$dateCarbon->dayOfWeek];
                    $sched = $emp->schedules->first(fn($s) => isset($s->pivot) && $s->pivot->day_of_week === $dayName);
                    if ($sched && $sched->start_time) {
                        $shiftName = $sched->name;
                        $shiftStartStr = $sched->start_time;
                    }
                }

                $lateMins = 0;
                if ($checkIn && $shiftStartStr) {
                    $inTimeSec = strtotime($dateStr . ' ' . $checkIn);
                    $shiftStartSec = strtotime($dateStr . ' ' . $shiftStartStr);
                    if ($inTimeSec !== false && $shiftStartSec !== false && $inTimeSec > $shiftStartSec) {
                        $lateMins = (int) floor(($inTimeSec - $shiftStartSec) / 60);
                    }
                }

                if ($lateMins <= 0) {
                    $lateMins = 1;
                }

                $deduction = $corrected->has($r->id) ? 0 : $lateMins * $ratePerMinute;
                $employeeLateMinutes += $lateMins;

                $details[] = [
                    'attendance_id'  => $r->id,
                    'date'           => $dateStr,
                    'shift_name'     => $shiftName,
                    'shift_start'    => substr($shiftStartStr, 0, 5),
                    'check_in'       => $checkIn ? substr($checkIn, 0, 5) : '--:--',
                    'late_minutes'   => $lateMins,
                    'deduction'      => $deduction,
                    'correction_exempt' => $corrected->has($r->id),
                ];
            }

            $totalEmpDeduction = array_sum(array_column($details, 'deduction'));
            $grandTotalLateMinutes += $employeeLateMinutes;
            $grandTotalDeduction += $totalEmpDeduction;

            $result[] = [
                'employee_id'        => $emp->id,
                'nik_ktp'            => $emp->nik_ktp,
                'name'               => $emp->user?->name ?? 'Karyawan',
                'department'         => $emp->department?->name ?? 'Umum',
                'position'           => $emp->position?->name ?? 'Staff',
                'total_late_days'    => count($details),
                'total_late_minutes' => $employeeLateMinutes,
                'rate_per_minute'    => $ratePerMinute,
                'total_deduction'    => $totalEmpDeduction,
                'details'            => $details,
            ];
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'month'                 => $month,
                'year'                  => $year,
                'rate_per_minute'       => $ratePerMinute,
                'grand_total_late_mins' => $grandTotalLateMinutes,
                'grand_total_deduction' => $grandTotalDeduction,
                'records'               => $result,
            ],
        ]);
    }
}

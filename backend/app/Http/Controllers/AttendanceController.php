<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckInRequest;
use App\Http\Requests\CheckOutRequest;
use App\Http\Resources\AttendanceResource;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\HolidayWorkAssignment;
use App\Models\LeaveRequest;
use App\Models\Notification;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\AbsenceReconciliationService;
use App\Support\AttendanceRules;
use App\Support\ScheduleRules;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Class AttendanceController
 *
 * Mengelola alur absen masuk (check-in) dan absen pulang (check-out) karyawan.
 * Mendukung validasi lokasi geofence (Haversine formula), batasan jam shift dinamis,
 * penyimpanan foto selfie (Base64), penanganan shift lintas hari (overnight),
 * riwayat kehadiran, serta notifikasi keterlambatan real-time.
 */
class AttendanceController extends Controller
{
    /**
     * Respons seragam untuk pembacaan GPS yang belum layak dipakai.
     * `retryable` memberi sinyal ke klien agar mengambil sampel baru, bukan
     * menyimpan koordinat lama atau menganggapnya sebagai kesalahan permanen.
     *
     * @param  array<string, mixed>  $gpsResult
     */
    private function gpsQualityErrorResponse(array $gpsResult): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $gpsResult['message'],
            'code' => $gpsResult['code'],
            'retryable' => (bool) ($gpsResult['retryable'] ?? true),
            'gps' => array_filter([
                'accuracy_meters' => $gpsResult['accuracy'] ?? null,
                'max_accuracy_meters' => $gpsResult['max_accuracy_meters'] ?? null,
                'age_seconds' => $gpsResult['age_seconds'] ?? null,
                'max_age_seconds' => $gpsResult['max_age_seconds'] ?? null,
            ], static fn ($value) => $value !== null),
        ], 422);
    }

    /** @param array<string, mixed> $assessment */
    private function geofenceErrorResponse(array $assessment): JsonResponse
    {
        $isUncertain = $assessment['status'] === 'uncertain';

        return response()->json([
            'success' => false,
            'message' => $isUncertain
                ? 'Posisi GPS masih belum pasti di batas area absensi. Tunggu hingga akurasi membaik, lalu coba kembali.'
                : 'Anda berada di luar radius lokasi absensi yang diizinkan.',
            'code' => $isUncertain ? 'GPS_GEOFENCE_UNCERTAIN' : 'GPS_OUTSIDE_GEOFENCE',
            'retryable' => true,
            'gps' => [
                'distance_meters' => (int) round($assessment['distance_meters']),
                'accuracy_meters' => (int) round($assessment['accuracy_meters']),
                'radius_meters' => (int) round($assessment['radius_meters']),
            ],
        ], 422);
    }

    /**
     * Memvalidasi GPS untuk check-in/check-out. Koordinat wajib selalu tersedia agar posisi
     * terekam di peta riwayat; pembatasan radius & akurasi ketat hanya berlaku jika geofence aktif
     * dan pegawai tidak sedang dinas luar / surat tugas.
     *
     * @return array{error?: JsonResponse, latitude?: float, longitude?: float, accuracy?: ?float, distance?: float, is_within_geofence?: bool}
     */
    private function resolveAttendanceGps(
        Employee $employee,
        Request $request,
        Carbon $now,
        bool $enableGpsValidation,
        bool $isGpsExempt,
        string $actionLabel
    ): array {
        $clientLat = $request->input('latitude');
        $clientLng = $request->input('longitude');
        $clientAcc = $request->input('accuracy');
        $locationTimestamp = $request->input('location_timestamp');

        if (! $enableGpsValidation || $isGpsExempt) {
            $gpsPresence = AttendanceRules::validateActiveGpsPresence($clientLat, $clientLng, $clientAcc);
            if (! $gpsPresence['valid']) {
                \Illuminate\Support\Facades\Log::warning("{$actionLabel} ditolak karena GPS tidak aktif.", [
                    'employee_id' => $employee->id,
                    'code' => $gpsPresence['code'],
                    'is_gps_exempt' => $isGpsExempt,
                    'gps_validation_enabled' => $enableGpsValidation,
                ]);

                return ['error' => $this->gpsQualityErrorResponse($gpsPresence)];
            }

            $refLat = (float) Setting::get('hospital_latitude', Setting::get('hospital_lat', '5.552740480177099'));
            $refLng = (float) Setting::get('hospital_longitude', Setting::get('hospital_lng', '95.33486560781716'));
            $distance = AttendanceRules::haversineDistanceMeters(
                $gpsPresence['latitude'],
                $gpsPresence['longitude'],
                $refLat,
                $refLng
            );

            return [
                'latitude' => $gpsPresence['latitude'],
                'longitude' => $gpsPresence['longitude'],
                'accuracy' => $gpsPresence['accuracy'],
                'distance' => $distance,
                'is_within_geofence' => true,
            ];
        }

        $gpsResult = AttendanceRules::validateGpsReading(
            $clientLat,
            $clientLng,
            $clientAcc,
            $locationTimestamp,
            $now
        );

        if (! $gpsResult['valid']) {
            \Illuminate\Support\Facades\Log::warning("{$actionLabel} ditolak karena kualitas GPS.", [
                'employee_id' => $employee->id,
                'code' => $gpsResult['code'],
                'accuracy' => $clientAcc,
            ]);

            return ['error' => $this->gpsQualityErrorResponse($gpsResult)];
        }

        $assessment = AttendanceRules::evaluateGeofence(
            $gpsResult['latitude'],
            $gpsResult['longitude'],
            $gpsResult['accuracy']
        );

        if (! $assessment['is_within']) {
            \Illuminate\Support\Facades\Log::warning(sprintf(
                '%s GPS ditolak: status=%s, jarak=%.0fm, akurasi=+/-%.0fm, radius=%.0fm.',
                $actionLabel,
                $assessment['status'],
                $assessment['distance_meters'],
                $assessment['accuracy_meters'],
                $assessment['radius_meters']
            ));

            return ['error' => $this->geofenceErrorResponse($assessment)];
        }

        return [
            'latitude' => $gpsResult['latitude'],
            'longitude' => $gpsResult['longitude'],
            'accuracy' => $gpsResult['accuracy'],
            'distance' => $assessment['distance_meters'],
            'is_within_geofence' => true,
        ];
    }

    /**
     * GET /api/attendance/today
     *
     * Mengambil status absensi hari ini milik karyawan yang sedang login.
     * Juga mendeteksi apakah hari ini karyawan sedang dalam masa cuti/izin/sakit aktif.
     *
     * @return JsonResponse
     */
    public function today(Request $request)
    {
        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan.'], 404);
        }

        $now = Carbon::now('Asia/Jakarta');
        $todayStr = $now->toDateString();

        // Ambil seluruh data absensi hari ini jika ada
        $allRecords = Attendance::where('employee_id', $employee->id)
            ->whereDate('date', $todayStr)
            ->get();

        // Prioritaskan cek apakah karyawan memiliki record check-in aktif yang BELUM check-out dan masih valid
        $openUnclosedCandidates = Attendance::where('employee_id', $employee->id)
            ->whereNotNull('check_in')
            ->whereNull('check_out')
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $openUnclosed = null;
        foreach ($openUnclosedCandidates as $cand) {
            if (AttendanceRules::isOpenAttendanceValidForCheckout($cand, $now)) {
                $openUnclosed = $cand;
                break;
            }
        }

        $record = null;
        $activeShift = null;
        $allShifts = [];

        if ($openUnclosed) {
            // Pegawai sedang berdinas & menunggu check-out. Kunci record & shift ke transaksi ini!
            $record = $openUnclosed;
            if ($openUnclosed->schedule_id) {
                $activeShift = Schedule::find($openUnclosed->schedule_id);
            }
            if (! $activeShift) {
                $activeShift = AttendanceRules::resolveShiftFor($employee, Carbon::parse($openUnclosed->date));
            }
            $allShifts = AttendanceRules::resolveAllShiftsFor($employee, Carbon::parse($openUnclosed->date));
            if ($activeShift && ! collect($allShifts)->contains('id', $activeShift->id)) {
                array_unshift($allShifts, $activeShift);
            }
            if (! $allRecords->contains('id', $openUnclosed->id)) {
                $allRecords->prepend($openUnclosed);
            }
        } else {
            // Belum ada check-in aktif / sudah check-out. Resolusi shift aktif untuk hari ini.
            $activeShift = AttendanceRules::resolveShiftFor($employee, $now, $now);
            $allShifts = AttendanceRules::resolveAllShiftsFor($employee, $now);

            if ($activeShift) {
                $record = $allRecords->firstWhere('schedule_id', $activeShift->id);
            }
            if (! $record) {
                $record = $allRecords->last();
            }
        }

        // Cek apakah ada pengajuan cuti/izin/sakit yang aktif hari ini
        $activeLeave = LeaveRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where('start_date', '<=', $todayStr)
            ->where(function ($q) use ($todayStr) {
                $q->where(function ($q2) use ($todayStr) {
                    $q2->whereNull('actual_end_date')
                        ->whereDate('end_date', '>=', $todayStr);
                })->orWhere(function ($q2) use ($todayStr) {
                    $q2->whereNotNull('actual_end_date')
                        ->whereDate('actual_end_date', '>=', $todayStr);
                });
            })
            ->first();

        $leaveData = null;
        if ($activeLeave) {
            $leaveData = [
                'type' => $activeLeave->type,
                'reason' => $activeLeave->reason,
            ];
        }

        $holiday = AttendanceRules::holidayOn(Carbon::today('Asia/Jakarta'));
        $holidayData = null;
        if ($holiday) {
            $holidayData = [
                'name' => $holiday->name,
                'is_assigned' => AttendanceRules::isAssignedToWorkOnHoliday($employee, $holiday),
            ];
        }

        $isExempt = AttendanceRules::isExemptFromGps($employee, Carbon::today('Asia/Jakarta'));
        $dinasReason = null;
        if ($isExempt) {
            $approvedLetter = $employee->approvedAssignmentLetterOn(Carbon::today('Asia/Jakarta'));
            if ($approvedLetter) {
                $dinasReason = 'Surat Tugas: '.$approvedLetter->title;
            } else {
                $dayName = AttendanceRules::dayNameFor(Carbon::today('Asia/Jakarta'));
                $sched = $employee->schedules()->wherePivot('day_of_week', $dayName)->first();
                $dinasReason = 'Shift: '.($sched ? $sched->name : 'Dinas Luar');
            }
        }

        return response()->json([
            'success' => true,
            'data' => $record ? new AttendanceResource($record) : null,
            'records' => AttendanceResource::collection($allRecords),
            'active_shift' => $activeShift ? [
                'id' => $activeShift->id,
                'name' => $activeShift->name,
                'start_time' => $activeShift->start_time,
                'end_time' => $activeShift->end_time,
                'color' => $activeShift->color,
            ] : null,
            'today_shifts' => array_map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'start_time' => $s->start_time,
                'end_time' => $s->end_time,
                'color' => $s->color,
            ], $allShifts),
            'active_leave' => $leaveData,
            'holiday' => $holidayData,
            'is_exempt_from_gps' => $isExempt,
            'dinas_reason' => $dinasReason,
        ]);
    }

    /**
     * GET /api/attendance/all-today
     *
     * Mengambil data kehadiran seluruh karyawan untuk hari berjalan (hanya untuk Admin).
     *
     * @return JsonResponse
     */
    public function allToday(AbsenceReconciliationService $absenceService)
    {
        $now = Carbon::now('Asia/Jakarta');
        $todayCarbon = $now->copy()->startOfDay();
        $todayStr = $todayCarbon->toDateString();

        $absenceService->reconcileOutstanding($now);
        $absenceService->reconcileDate($todayCarbon, $now);

        $hasWorkDateCol = Schema::hasColumn('employee_schedule', 'work_date');

        // Ambil semua karyawan aktif tanpa memuat ribuan row work_date historis
        $employees = Employee::with([
            'user',
            'department',
            'position',
            'schedules' => function ($query) use ($hasWorkDateCol) {
                if ($hasWorkDateCol) {
                    $query->wherePivotNull('work_date');
                }
            },
            'schedules.children',
        ])
            ->where('status', 'active')
            ->get();

        $employeeIds = $employees->pluck('id')->all();

        // Ambil data absensi aktual hari ini (utamakan record yang sudah memiliki check_in dan check_out)
        $attendancesList = Attendance::with(['schedule', 'holiday', 'employee.user', 'employee.department', 'employee.position'])
            ->whereDate('date', $todayStr)
            ->orderByRaw('CASE WHEN check_in IS NOT NULL AND check_out IS NOT NULL THEN 1 WHEN check_in IS NOT NULL THEN 2 WHEN check_out IS NOT NULL THEN 3 ELSE 4 END')
            ->orderBy('id', 'desc')
            ->get();

        $attendances = collect();
        foreach ($attendancesList as $attRec) {
            if (! $attendances->has($attRec->employee_id)) {
                $attendances->put($attRec->employee_id, $attRec);
            }
        }

        // Pre-fetch cuti/izin disetujui dan hari libur nasional sekali di luar loop
        $leavesToday = $employeeIds === []
            ? collect()
            : LeaveRequest::where('status', 'approved')
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('start_date', '<=', $todayStr)
                ->where(function ($q) use ($todayStr) {
                    $q->where(function ($q2) use ($todayStr) {
                        $q2->whereNull('actual_end_date')->whereDate('end_date', '>=', $todayStr);
                    })->orWhere(function ($q2) use ($todayStr) {
                        $q2->whereNotNull('actual_end_date')->whereDate('actual_end_date', '>=', $todayStr);
                    });
                })
                ->get()
                ->keyBy('employee_id');

        $holiday = AttendanceRules::holidayOn($todayCarbon);
        $holidayAssignedSet = $holiday
            ? HolidayWorkAssignment::where('holiday_id', $holiday->id)->pluck('employee_id')->flip()
            : collect();

        $records = [];
        foreach ($employees as $emp) {
            if ($attendances->has($emp->id)) {
                $att = $attendances->get($emp->id);
                $records[] = $this->formatRecord($att, withEmployee: true);
            } else {
                // Cari jadwal shift hari ini via AttendanceRules (Prioritas 1 -> 2 -> 3)
                $schedule = AttendanceRules::resolveShiftFor($emp, $todayCarbon, $now);

                $isOffShift = false;
                if ($schedule) {
                    $uName = strtoupper($schedule->name);
                    if (str_contains($uName, 'LIBUR') || str_contains($uName, 'LJ') || str_contains($uName, 'OFF')) {
                        $isOffShift = true;
                    }
                }

                if ($leavesToday->has($emp->id)) {
                    $leave = $leavesToday->get($emp->id);
                    $status = $leave->type;
                    $shiftName = $schedule ? $schedule->name : 'Cuti / Izin';
                    $note = $leave->reason ?: 'Cuti / Izin Disetujui';
                } elseif (! $schedule || $isOffShift) {
                    $status = 'tidak_ada_shift';
                    $shiftName = $schedule ? $schedule->name : 'Tidak Ada Shift';
                    $note = $isOffShift ? 'Libur Jaga (LJ) — Tidak Wajib Absen' : 'Hari Libur / Tidak Ada Shift';
                } elseif ($emp->join_date && $emp->join_date->gt($todayCarbon)) {
                    $status = 'tidak_ada_shift';
                    $shiftName = $schedule->name;
                    $note = 'Belum Mulai Bekerja';
                } else {
                    $shiftName = $schedule->name;

                    if ($holiday && ! $holidayAssignedSet->has($emp->id)) {
                        $status = 'belum_hadir';
                        $note = 'Hari Libur (Tidak Wajib)';
                    } elseif ($absenceService->isCheckinWindowClosed($todayCarbon, $schedule, $now)) {
                        $status = 'alpha';
                        $note = 'Tidak Hadir Tanpa Keterangan'.($holiday ? ' (Mangkir Penugasan)' : '');
                    } else {
                        $status = 'belum_hadir';
                        $note = 'Belum Absen Masuk';
                    }
                }

                $records[] = [
                    'id' => null,
                    'date' => $todayStr,
                    'check_in' => null,
                    'check_out' => null,
                    'status' => $status,
                    'duration_min' => null,
                    'latitude' => null,
                    'longitude' => null,
                    'accuracy' => null,
                    'is_within_geofence' => false,
                    'note' => $note,
                    'image_check_in' => null,
                    'image_check_out' => null,
                    'shift_name' => $shiftName,
                    'employee' => [
                        'id' => $emp->id,
                        'name' => $emp->user?->name ?? 'Karyawan',
                        'nik_ktp' => $emp->nik_ktp,
                        'department' => $emp->department?->name ?? 'Umum',
                        'position' => $emp->position?->name ?? 'Staff',
                        'profile_picture' => $this->formatPhotoUrl($emp->user?->profile_picture),
                    ],
                ];
            }
        }

        return response()->json(['success' => true, 'data' => $records]);
    }

    /**
     * POST /api/attendance/check-in
     *
     * Melakukan absensi masuk (check-in) karyawan.
     * Meliputi validasi status sistem, validasi masa cuti/izin aktif, pencegahan absensi ganda,
     * validasi radius koordinat GPS (geofence), penentuan status (hadir vs telat),
     * serta penyimpanan foto selfie.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function checkIn(CheckInRequest $request)
    {
        \Illuminate\Support\Facades\Log::info('Check-in request inputs: '.json_encode($request->all()));

        $validated = $request->validated();

        // 1. Validasi keaktifan sistem absensi secara global
        $systemActive = Setting::get('system_active', '1');
        if ($systemActive === '0') {
            return response()->json([
                'success' => false,
                'message' => 'Sistem absensi sedang dinonaktifkan oleh administrator.',
            ], 403);
        }

        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan.'], 404);
        }

        // 2. Validasi apakah karyawan masih memiliki absensi shift yang belum di-checkout
        $now = Carbon::now('Asia/Jakarta');
        $todayStr = $now->toDateString();

        // Cari semua record yang belum di-checkout (tidak hanya kemarin, tapi juga hari-hari sebelumnya)
        $unclosedRecords = Attendance::where('employee_id', $employee->id)
            ->whereDate('date', '<', $todayStr)
            ->whereNotNull('check_in')
            ->whereNull('check_out')
            ->orderBy('date', 'desc')
            ->get();

        foreach ($unclosedRecords as $unclosedRecord) {
            // Cek apakah record ini masih dalam window checkout yang valid
            if (AttendanceRules::isOpenAttendanceValidForCheckout($unclosedRecord, $now)) {
                // Window checkout masih buka → blokir check-in, minta user checkout dulu
                $yShift = $unclosedRecord->schedule_id ? Schedule::find($unclosedRecord->schedule_id) : null;
                if (! $yShift) {
                    $yShift = AttendanceRules::resolveShiftFor($employee, Carbon::parse($unclosedRecord->date));
                }
                $shiftLabel = $yShift ? $yShift->name : 'shift sebelumnya';

                return response()->json([
                    'success' => false,
                    'message' => 'Check-in ditolak: Anda belum melakukan check-out untuk '.$shiftLabel.' ('.Carbon::parse($unclosedRecord->date)->format('d/m/Y').'). Silakan lakukan check-out terlebih dahulu.',
                ], 422);
            } else {
                // Window checkout sudah kedaluwarsa; record lama tetap tidak lengkap.
                // Shift lama sudah berakhir. Biarkan check_out tetap NULL agar
                // riwayat mencatatnya sebagai "Tidak Lengkap", tetapi jangan
                // menghalangi check-in pegawai pada shift berikutnya.
                \Illuminate\Support\Facades\Log::info(
                    "Leaving stale attendance #{$unclosedRecord->id} incomplete for employee #{$employee->id} (date: {$unclosedRecord->date})"
                );
            }
        }

        // 4. Tentukan waktu check-in & resolve active shift untuk saat ini
        $todayShift = AttendanceRules::resolveShiftFor($employee, $now, $now);
        $isFallback = false;

        if (! $todayShift) {
            return response()->json([
                'success' => false,
                'message' => 'Anda belum memiliki jadwal shift untuk saat ini. Silakan hubungi Penanggung Jawab Bagian atau Administrator.',
            ], 422);
        }

        // 3. Validasi absensi ganda pada shift yang sama hari ini
        $existing = Attendance::withTrashed()
            ->where('employee_id', $employee->id)
            ->where('date', today()->toDateString())
            ->where(function ($q) use ($todayShift) {
                $q->where('schedule_id', $todayShift->id)
                    ->orWhereNull('schedule_id');
            })
            ->first();

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
                $existing->status = 'alpha';
                $existing->save();
            }

            if (in_array($existing->status, ['sakit', 'izin', 'cuti'])) {
                $typeName = $existing->status === 'sakit' ? 'Sakit' : ($existing->status === 'izin' ? 'Izin' : 'Cuti');

                return response()->json([
                    'success' => false,
                    'message' => "Check-in ditolak: Anda sedang dalam masa {$typeName} untuk hari ini.",
                ], 422);
            }

            if ($existing->check_in) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda sudah melakukan check-in untuk '.$todayShift->name.' hari ini pukul '.substr($existing->check_in, 0, 5).'.',
                    'errors' => null,
                ], 409);
            }
        }

        // Tentukan tipe shift harian
        $shiftType = AttendanceRules::shiftTypeFor($employee, $now);

        // 5. Validasi GPS & Geofence (koordinat wajib selalu aktif untuk peta riwayat)
        $enableGpsValidation = (Setting::get('enable_gps_validation', '1') !== '0');

        // ── PENGECEKAN DINAS LUAR (Surat Tugas) ──
        $activeDinasLuarLetter = $employee->approvedAssignmentLetterOn(Carbon::today('Asia/Jakarta'));
        $isDinasLuar = ($activeDinasLuarLetter !== null);
        $isGpsExempt = AttendanceRules::isExemptFromGps($employee, $now);

        if ($isDinasLuar) {
            \Illuminate\Support\Facades\Log::info(
                "Dinas luar bypass geofence for employee #{$employee->id}: {$activeDinasLuarLetter->title} (ID: {$activeDinasLuarLetter->id})"
            );
        }

        $gpsResolution = $this->resolveAttendanceGps(
            $employee,
            $request,
            $now,
            $enableGpsValidation,
            $isGpsExempt,
            'Check-in'
        );
        if (isset($gpsResolution['error'])) {
            return $gpsResolution['error'];
        }

        $clientLat = $gpsResolution['latitude'];
        $clientLng = $gpsResolution['longitude'];
        $clientAcc = $gpsResolution['accuracy'];
        $distance = $gpsResolution['distance'];
        $isWithinGeofence = $gpsResolution['is_within_geofence'];

        // 6. Tentukan status ketepatan waktu check-in
        $today = today()->toDateString();
        $dateObj = Carbon::parse($today);

        // Cari jam mulai shift dari database / helper
        $shiftStartTimeStr = $todayShift->start_time ?? ($shiftType === 'saturday' ? '08:30:00' : '08:30:00');
        $shiftStart = Carbon::parse($today.' '.$shiftStartTimeStr);
        $checkinWindowEnd = $shiftStart->copy()->addHours(6);

        $tepatWaktuMinutes = (int) Setting::get('tepat_waktu_tolerance_minutes', '10');
        $toleranceMinutes = (int) Setting::get('attendance_late_tolerance_minutes', '10');

        $classification = AttendanceRules::classifyCheckin($now, $shiftStart, $checkinWindowEnd, $tepatWaktuMinutes, $toleranceMinutes);
        $status = $classification['status'];
        $punctuality = $classification['punctuality'];
        $effectiveCheckinTime = $classification['effective_checkin_time'];

        // Simpan file foto check-in (sama seperti check-out)
        $photoUrl = null;
        if ($request->hasFile('photo')) {
            $path = $request->file('photo')->store('attendance-photos', 'public');
            $photoUrl = '/storage/'.$path;
        } elseif ($request->input('photo_url')) {
            // Fallback: jika dikirim sebagai string URL (base64 atau URL langsung)
            $photoUrl = $request->input('photo_url');
        }

        // 7. Simpan atau update record absensi secara atomic (DB Transaction dengan Pessimistic Locking)
        try {
            $record = DB::transaction(function () use (
                $employee, $today, $todayShift, $now, $status, $punctuality, $effectiveCheckinTime,
                $clientLat, $clientLng, $clientAcc, $isWithinGeofence, $distance, $photoUrl, $request,
                $isDinasLuar, $activeDinasLuarLetter
            ) {
                $lockedExisting = Attendance::where('employee_id', $employee->id)
                    ->where('date', $today)
                    ->where(function ($q) use ($todayShift) {
                        $q->where('schedule_id', $todayShift->id)
                            ->orWhereNull('schedule_id');
                    })
                    ->lockForUpdate()
                    ->first();

                if ($lockedExisting) {
                    if ($lockedExisting->trashed()) {
                        $lockedExisting->restore();
                        $lockedExisting->status = 'alpha';
                        $lockedExisting->save();
                    }

                    if (in_array($lockedExisting->status, ['sakit', 'izin', 'cuti'])) {
                        $typeName = $lockedExisting->status === 'sakit' ? 'Sakit' : ($lockedExisting->status === 'izin' ? 'Izin' : 'Cuti');
                        throw new \Exception("Check-in ditolak: Anda sedang dalam masa {$typeName} untuk hari ini.", 422);
                    }

                    if ($lockedExisting->check_in) {
                        $timeStr = substr($lockedExisting->check_in, 0, 5);
                        throw new \Exception("Anda sudah melakukan check-in untuk {$todayShift->name} hari ini pukul {$timeStr}.", 409);
                    }
                }

                $attendanceData = [
                    'schedule_id' => $todayShift->id,
                    'check_in' => $now->format('H:i:s'),
                    'status' => $status,
                    'note' => null, // Reset/clear stale leave note upon check-in
                    'checkin_punctuality' => $punctuality,
                    'effective_checkin_time' => $effectiveCheckinTime,
                    'latitude' => $clientLat,
                    'longitude' => $clientLng,
                    'accuracy' => $clientAcc,
                    'is_within_geofence' => $isWithinGeofence,
                    'checkin_photo_url' => $photoUrl,
                    'image_check_in' => $photoUrl, // backward compatibility
                    'checkin_latitude' => $clientLat,
                    'checkin_longitude' => $clientLng,
                    'checkin_distance_meters' => $distance !== null ? (int) round($distance) : null,
                    'checkin_location_note' => $request->input('location_note'),
                    // Dinas Luar (Surat Tugas bypass GPS)
                    'is_dinas_luar' => $isDinasLuar,
                    'assignment_letter_id' => $isDinasLuar && $activeDinasLuarLetter ? $activeDinasLuarLetter->id : null,
                ];

                if ($lockedExisting) {
                    $lockedExisting->update($attendanceData);

                    return $lockedExisting;
                } else {
                    $attendanceData['employee_id'] = $employee->id;
                    $attendanceData['date'] = $today;

                    return Attendance::create($attendanceData);
                }
            });
        } catch (QueryException $e) {
            \Log::error('Check-in QueryException: '.$e->getMessage(), [
                'code' => $e->getCode(),
                'errorInfo' => $e->errorInfo,
            ]);
            // Tangkap duplikasi entry jika constraint unique terpicu
            if (isset($e->errorInfo[1]) && $e->errorInfo[1] == 1062) {
                $dup = Attendance::where('employee_id', $employee->id)
                    ->where('date', $today)
                    ->first();
                $timeStr = $dup && $dup->check_in ? substr($dup->check_in, 0, 5) : '--:--';

                return response()->json([
                    'success' => false,
                    'message' => "Anda sudah melakukan check-in hari ini pukul {$timeStr}.",
                    'errors' => null,
                ], 409);
            }

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan database saat menyimpan absensi.',
                'error_detail' => $e->getMessage(),
            ], 500);
        } catch (\Exception $e) {
            $code = $e->getCode();
            if ($code === 409) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'errors' => null,
                ], 409);
            }
            if ($code === 422) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }
            throw $e;
        }

        $holiday = AttendanceRules::holidayOn(Carbon::parse($record->date));
        if ($holiday) {
            $record->update([
                'is_holiday_work' => true,
                'holiday_id' => $holiday->id,
            ]);
        }

        // Kirim notifikasi keterlambatan ke administrator jika statusnya terlambat
        if ($status === 'telat') {
            $notifLate = Setting::get('notif_late', '1');
            if ($notifLate !== '0') {
                $admins = User::whereIn('role', ['admin', 'super_admin'])->get();
                foreach ($admins as $admin) {
                    // Cegah duplikasi notifikasi harian untuk karyawan terlambat yang sama
                    $exists = Notification::where('user_id', $admin->id)
                        ->where('type', 'attendance')
                        ->where('data->employee_id', $employee->id)
                        ->whereDate('created_at', today())
                        ->exists();

                    if (! $exists) {
                        Notification::create([
                            'user_id' => $admin->id,
                            'title' => 'Karyawan Terlambat',
                            'body' => ($employee->user?->name ?? 'Karyawan').' terlambat check-in pada pukul '.substr($record->check_in, 0, 5).' WIB.',
                            'type' => 'attendance',
                            'data' => ['attendance_id' => $record->id, 'employee_id' => $employee->id],
                        ]);
                    }
                }
            }

            // Kirim notifikasi email ke admin jika diaktifkan
            $notifEmail = Setting::get('notif_email', '1');
            if ($notifEmail !== '0') {
                $admins = User::whereIn('role', ['admin', 'super_admin'])->get();
                foreach ($admins as $admin) {
                    try {
                        Mail::raw(
                            "Halo {$admin->name},\n\nKaryawan ".($employee->user?->name ?? 'Karyawan')." terlambat melakukan check-in hari ini.\n\nDetail:\n- Jam Absen: ".substr($record->check_in, 0, 5)." WIB\n- Status: Terlambat\n\nSilakan cek detail absensi di sistem RSUCL.",
                            function ($message) use ($admin) {
                                $message->to($admin->email)
                                    ->subject('Peringatan Keterlambatan Karyawan - RSUCL');
                            }
                        );
                    } catch (\Exception $e) {
                        \Illuminate\Support\Facades\Log::error('Gagal mengirim email keterlambatan: '.$e->getMessage());
                    }
                }
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Check-in berhasil.',
            'data' => new AttendanceResource($record),
        ]);
    }

    /**
     * POST /api/attendance/check-out
     *
     * Melakukan absensi pulang (check-out) karyawan.
     * Mendukung deteksi shift normal maupun shift lintas malam (overnight).
     * Melakukan validasi geofence, window waktu check-out (termasuk diskriminasi hari Sabtu),
     * serta meng-update database absensi berjalan.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function checkOut(CheckOutRequest $request)
    {
        \Illuminate\Support\Facades\Log::info('Check-out request inputs: '.json_encode($request->all()));

        $validated = $request->validated();

        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan.'], 404);
        }

        // 1. Cari data check-in hari ini yang belum check-out
        $now = Carbon::now('Asia/Jakarta');
        $todayStr = $now->toDateString();
        $yesterdayStr = $now->copy()->subDay()->toDateString();

        $todayShift = AttendanceRules::resolveShiftFor($employee, $now, $now);

        $record = null;
        if ($todayShift) {
            $record = Attendance::where('employee_id', $employee->id)
                ->whereDate('date', $todayStr)
                ->where('schedule_id', $todayShift->id)
                ->whereNotNull('check_in')
                ->whereNull('check_out')
                ->first();
        }

        if (! $record) {
            $record = Attendance::where('employee_id', $employee->id)
                ->whereDate('date', $todayStr)
                ->whereNotNull('check_in')
                ->whereNull('check_out')
                ->first();
        }

        // 2. Fallback untuk record check-in yang belum di-checkout (lembur / lintas hari / shift malam yang masih valid):
        if (! $record) {
            $unclosedCandidates = Attendance::where('employee_id', $employee->id)
                ->whereNotNull('check_in')
                ->whereNull('check_out')
                ->orderBy('date', 'desc')
                ->get();
            foreach ($unclosedCandidates as $cand) {
                if (AttendanceRules::isOpenAttendanceValidForCheckout($cand, $now)) {
                    $record = $cand;
                    break;
                }
            }
        }

        // Fallback terakhir: jika tidak ada record unclosed, ambil record hari ini
        if (! $record) {
            $record = Attendance::where('employee_id', $employee->id)
                ->whereDate('date', $todayStr)
                ->whereNotNull('check_in')
                ->first();
        }

        if (! $record || ! $record->check_in) {
            return response()->json([
                'success' => false,
                'message' => 'Anda belum melakukan check-in.',
            ], 422);
        }

        if ($record->check_out) {
            return response()->json([
                'success' => false,
                'message' => 'Anda sudah melakukan check-out hari ini pada pukul '.$record->check_out.'.',
            ], 422);
        }

        // Gunakan tanggal dari record check-in asli untuk validasi shift
        $shiftDate = Carbon::parse($record->date);
        $todayShift = null;
        if ($record->schedule_id) {
            $todayShift = Schedule::find($record->schedule_id);
        }
        if (! $todayShift) {
            $todayShift = AttendanceRules::resolveShiftFor($employee, $shiftDate, $now);
        }
        if (! $todayShift) {
            $todayShift = $this->getEmployeeTodayShift($employee, $shiftDate);
        }

        if (! $todayShift) {
            return response()->json([
                'success' => false,
                'message' => 'Check-out ditolak: Tidak ada jadwal shift yang terasosiasi dengan absensi ini.',
            ], 422);
        }

        // Tentukan tipe shift harian
        $shiftType = AttendanceRules::shiftTypeFor($employee, $shiftDate);

        // 3. Validasi GPS & Geofence (koordinat wajib selalu aktif untuk peta riwayat)
        $enableGpsValidation = (Setting::get('enable_gps_validation', '1') !== '0');
        $isGpsExempt = AttendanceRules::isExemptFromGps($employee, $shiftDate);

        $gpsResolution = $this->resolveAttendanceGps(
            $employee,
            $request,
            $now,
            $enableGpsValidation,
            $isGpsExempt,
            'Check-out'
        );
        if (isset($gpsResolution['error'])) {
            return $gpsResolution['error'];
        }

        $clientLat = $gpsResolution['latitude'];
        $clientLng = $gpsResolution['longitude'];
        $clientAcc = $gpsResolution['accuracy'];
        $distance = $gpsResolution['distance'];
        $isWithinGeofence = $gpsResolution['is_within_geofence'];

        // Tentukan waktu check-out
        $now = Carbon::now('Asia/Jakarta');

        $shiftStart = substr($todayShift->start_time, 0, 5);
        $shiftEnd = substr($todayShift->end_time, 0, 5);

        // 4. Hitung parameter batas pembukaan & penutupan check-out (Diferensiasi Hari Sabtu vs Hari Biasa)
        $isSaturday = Carbon::parse($record->date)->dayOfWeek === Carbon::SATURDAY;
        if ($isSaturday) {
            $satOpenOffset = (int) Setting::get('sat_checkout_open', '0');
            $satCloseOffset = (int) Setting::get('sat_checkout_close', '60');
            $checkoutOpen = ($satOpenOffset > 0) ? $this->subMins($shiftEnd, $satOpenOffset) : $shiftEnd;
            $checkoutClose = $this->addMins($shiftEnd, $satCloseOffset);
        } else {
            $wkOpenOffset = (int) Setting::get('checkout_open', '0');
            $wkCloseOffset = (int) Setting::get('checkout_close', '60');
            $checkoutOpen = ($wkOpenOffset > 0) ? $this->subMins($shiftEnd, $wkOpenOffset) : $shiftEnd;
            $checkoutClose = $this->addMins($shiftEnd, $wkCloseOffset);
        }
        $isOvernight = $this->timeToMins($shiftEnd) < $this->timeToMins($shiftStart);

        $nowMins = $now->hour * 60 + $now->minute;
        $openMins = $this->timeToMins($checkoutOpen);
        $closeMins = $this->timeToMins($checkoutClose);

        // 5. Validasi window check-out
        // Batas akhir checkout dihapus agar karyawan tetap bisa checkout terlambat (lembur)
        // dan keterangannya tersimpan ke database untuk diproses persetujuannya oleh admin.

        // 6. Klasifikasi Pulang Cepat / Lembur
        $employee->load('schedules'); // Pastikan relasi ter-load untuk ScheduleRules
        $expectedCheckout = ScheduleRules::expectedCheckoutTime($employee, $shiftDate, $todayShift);
        $earlyGrace = (int) Setting::get('early_checkout_grace_minutes', '15');
        $overtimeGrace = (int) Setting::get('overtime_grace_minutes', '15');

        $classification = ScheduleRules::classifyCheckout($now, $expectedCheckout, $earlyGrace, $overtimeGrace);

        // Validasi & fallback: jika pulang cepat, pastikan alasan terisi
        $earlyReason = $request->input('early_checkout_reason');
        if ($classification['is_early'] && empty($earlyReason)) {
            $earlyReason = 'Pulang kerja (sesuai jam dinas)';
        }

        // Simpan file foto check-out wajib
        $photoUrl = null;
        if ($request->hasFile('photo')) {
            $path = $request->file('photo')->store('attendance-photos', 'public');
            $photoUrl = '/storage/'.$path;
        }

        // 7. Bangun data update untuk database
        $updateData = [
            'check_out' => $now->format('H:i:s'),
            'latitude' => $clientLat,
            'longitude' => $clientLng,
            'accuracy' => $clientAcc,
            'is_within_geofence' => $isWithinGeofence,
            'checkout_photo_url' => $photoUrl,
            'image_check_out' => $photoUrl, // backward compatibility
            'checkout_latitude' => $clientLat,
            'checkout_longitude' => $clientLng,
            'checkout_distance_meters' => $distance !== null ? (int) round($distance) : null,
            'checkout_location_note' => $request->input('location_note') ?? 'Gedung RSUCL / Area RS',
        ];

        // Data pulang cepat — dicatat saja, tidak memerlukan persetujuan
        if ($classification['is_early']) {
            $updateData['is_early_checkout'] = true;
            $updateData['early_checkout_reason'] = $earlyReason;
        }

        // Data lembur (Sistem Baru & Lama Berdampingan untuk Kompatibilitas)
        $attendanceService = new AttendanceService;
        $overtimeCalc = $attendanceService->hitungStatusLembur($employee, $now, $shiftDate, $todayShift);

        if ($overtimeCalc['is_lembur']) {
            // Simpan ke kolom baru (internal detection)
            $updateData['jam_pulang_normal'] = $overtimeCalc['jam_pulang_normal'];
            $updateData['is_lembur'] = true;
            $updateData['durasi_lembur_menit'] = $overtimeCalc['durasi_lembur_menit'];
            $updateData['keterangan_lembur'] = null;
            $updateData['status_approval_lembur'] = null; // New system uses OvertimeRequest for approval flow

            // Sinkronkan ke kolom legacy demi kompatibilitas backward
            $updateData['is_overtime'] = true;
            $updateData['overtime_minutes'] = $overtimeCalc['durasi_lembur_menit'];
            $updateData['overtime_note'] = null;
            $updateData['overtime_status'] = null;
        } else {
            // Set data lembur kosong jika tidak lembur
            $updateData['jam_pulang_normal'] = $overtimeCalc['jam_pulang_normal'];
            $updateData['is_lembur'] = false;
            $updateData['durasi_lembur_menit'] = 0;
            $updateData['keterangan_lembur'] = null;
            $updateData['status_approval_lembur'] = null;
            $updateData['overtime_status'] = null;
        }

        // 8. Update database
        $record->update($updateData);

        $message = 'Check-out berhasil.';
        if ($overtimeCalc['is_lembur']) {
            $message = 'Check-out berhasil. Kamu melewati batas jam checkout (tetapi tetap dapat absen pulang).';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => new AttendanceResource($record),
            'is_early_checkout' => $classification['is_early'],
            'is_overtime' => $overtimeCalc['is_lembur'],
            'overtime_minutes' => $overtimeCalc['durasi_lembur_menit'],
        ]);
    }

    /**
     * GET /api/attendance/history
     *
     * Mengambil riwayat absensi.
     * Jika melampirkan parameter query 'month' & 'year', sistem akan menjana (generate) laporan bulanan lengkap
     * termasuk kalkulasi Alpa/off-day (menggunakan model Attendance::getMonthlyReportData).
     * Jika tanpa parameter, akan mengambil 100 log riwayat absensi mentah terakhir.
     *
     * @return JsonResponse
     */
    public function history(Request $request)
    {
        $user = $request->user();
        \Illuminate\Support\Facades\Log::info('History request by user ID: '.($user ? $user->id : 'null').' | Role: '.($user ? $user->role : 'null'));
        \Illuminate\Support\Facades\Log::info('Query params: '.json_encode($request->all()));

        // Kasus A: Filter bulanan spesifik (menghasilkan laporan lengkap)
        if ($request->has('month') && $request->has('year')) {
            $month = max(1, min(12, (int) $request->query('month', now('Asia/Jakarta')->month)));
            $year = max(2020, min(2100, (int) $request->query('year', now('Asia/Jakarta')->year)));
            $employeeId = ! $user->isAdmin() ? ($user->employee?->id) : null;
            \Illuminate\Support\Facades\Log::info("Monthly history filter applied. Month: {$month}, Year: {$year}, Employee ID: ".($employeeId ?? 'null'));

            if (! $user->isAdmin() && ! $employeeId) {
                return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan.'], 404);
            }

            $records = Attendance::getMonthlyReportData($month, $year, $employeeId);
            if ($user && $user->role === 'employee') {
                foreach ($records as &$record) {
                    unset(
                        $record['is_overtime'],
                        $record['overtime_minutes'],
                        $record['overtime_note'],
                        $record['overtime_status'],
                        $record['overtime_reviewed_by'],
                        $record['overtime_reviewed_at'],
                        $record['overtime_admin_note'],
                        $record['jam_pulang_normal'],
                        $record['is_lembur'],
                        $record['durasi_lembur_menit'],
                        $record['keterangan_lembur'],
                        $record['status_approval_lembur']
                    );
                }
            }
            \Illuminate\Support\Facades\Log::info('Monthly records count returned: '.count($records));

            return response()->json(['success' => true, 'data' => $records]);
        }

        // Kasus B: Mengambil 100 log absensi mentah terakhir
        $query = Attendance::with(['employee.user', 'employee.department', 'employee.schedules'])
            ->orderBy('date', 'desc')
            ->limit(100);

        if (! $user->isAdmin()) {
            $employee = $user->employee;
            if (! $employee) {
                return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan.'], 404);
            }
            \Illuminate\Support\Facades\Log::info("Filtering history query for non-admin employee ID: {$employee->id}");
            $query->where('employee_id', $employee->id);
        } else {
            \Illuminate\Support\Facades\Log::info('User is admin. No employee filter applied to history query.');
        }

        $records = AttendanceResource::collection($query->get());
        \Illuminate\Support\Facades\Log::info('Query records count returned: '.count($records));

        return response()->json(['success' => true, 'data' => $records]);
    }

    // ── Private Helpers ───────────────────────────────────────────────

    /**
     * Mengubah string format waktu "HH:mm" atau "HH:mm:ss" ke jumlah total menit dari tengah malam.
     * Mempermudah operasi matematika pembandingan waktu.
     *
     * @return int Jumlah menit
     */
    private function timeToMins(string $hhmm): int
    {
        [$h, $m] = explode(':', $hhmm);

        return (int) $h * 60 + (int) $m;
    }

    /**
     * Menambahkan sejumlah menit ke format string "HH:mm".
     *
     * @return string String "HH:mm" baru
     */
    private function addMins(string $hhmm, int $mins): string
    {
        $total = $this->timeToMins($hhmm) + $mins;

        return sprintf('%02d:%02d', intdiv($total, 60) % 24, $total % 60);
    }

    /**
     * Mengurangi sejumlah menit dari format string "HH:mm".
     *
     * @return string String "HH:mm" baru
     */
    private function subMins(string $hhmm, int $mins): string
    {
        $total = $this->timeToMins($hhmm) - $mins;
        if ($total < 0) {
            $total += 24 * 60;
        }

        return sprintf('%02d:%02d', intdiv($total, 60) % 24, $total % 60);
    }

    /**
     * Mengambil jadwal shift kerja karyawan yang berlaku hari ini.
     *
     * @param  Carbon  $now  Tanggal/waktu pembanding
     */
    private function getEmployeeTodayShift(Employee $employee, Carbon $now): ?Schedule
    {
        // 1. Coba resolve via AttendanceRules (Mendukung work_date, roster tanggal spesifik & sub-shift)
        $schedule = AttendanceRules::resolveShiftFor($employee, $now, $now);

        $dayMap = [
            0 => 'Minggu', 1 => 'Senin', 2 => 'Selasa',
            3 => 'Rabu',   4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu',
        ];
        $todayName = $dayMap[$now->dayOfWeek];

        // 2. Fallback ke pivot mingguan
        if (! $schedule) {
            $schedule = $employee->schedules()->wherePivot('day_of_week', $todayName)->first();
        }

        if (! $schedule) {
            return null;
        }

        // Jika schedule adalah parent template yang memiliki children, kita cari sub-shift yang cocok
        if ($schedule->parent_id === null && $schedule->children()->exists()) {
            // Cek apakah karyawan sudah melakukan check-in hari ini
            $record = Attendance::where('employee_id', $employee->id)
                ->whereDate('date', $now->toDateString())
                ->first();

            $timeToMatch = $now;
            if ($record && $record->check_in) {
                // Gunakan jam check-in yang sudah tercatat
                $timeToMatch = Carbon::parse($record->check_in);
            }

            $matchedChild = $this->resolveActiveSubShift($schedule, $todayName, $timeToMatch);
            if ($matchedChild) {
                // Kloning parent model dan timpa start_time / end_time menggunakan data anak agar tidak merusak logika penanganan absensi di tempat lain
                $cloned = $schedule->replicate();
                $cloned->id = $matchedChild->id; // Gunakan ID anak agar data attendance mereferensikan sub-shift secara benar
                $cloned->start_time = $matchedChild->start_time;
                $cloned->end_time = $matchedChild->end_time;
                $cloned->name = $matchedChild->name;
                $cloned->exists = true;

                return $cloned;
            }
        }

        return $schedule;
    }

    /**
     * Mencocokkan sub-shift (anak) yang aktif di bawah parent template berdasarkan jam kerja/check-in saat ini.
     */
    private function resolveActiveSubShift(Schedule $parent, string $todayName, Carbon $now): ?Schedule
    {
        $children = $parent->children()->get();
        if ($children->isEmpty()) {
            return null;
        }

        $nowMins = $now->hour * 60 + $now->minute;

        // Toleransi global dari settings (default: 30 menit sebelum, 60 menit sesudah)
        $checkinOpenOffset = (int) Setting::get('checkin_open', '30');
        $closeCheckinOffset = (int) Setting::get('close_checkin', '60');

        $matched = null;
        $closestDiff = 999999;

        foreach ($children as $child) {
            // Evaluasi kecocokan berdasarkan hari jika nama sub-shift memuat hari spesifik (seperti Sabtu, Senin-Jumat)
            $nameLower = strtolower($child->name);
            if (str_contains($nameLower, 'sabtu') && $todayName !== 'Sabtu') {
                continue;
            }
            if (str_contains($nameLower, 'senin–jumat') && $todayName === 'Sabtu') {
                continue;
            }
            if (str_contains($nameLower, 'sen-jum') && $todayName === 'Sabtu') {
                continue;
            }

            // Hitung rentang check-in untuk sub-shift ini
            $startTime = substr($child->start_time, 0, 5);
            $startMins = $this->timeToMins($startTime);

            $openLimitMins = $startMins - $checkinOpenOffset;
            $closeLimitMins = $startMins + $closeCheckinOffset;

            // Handle overnight check-in window
            if ($openLimitMins < 0) {
                $openLimitMins += 1440;
            }

            // Evaluasi apakah waktu sekarang berada dalam rentang pintu absensi masuk
            $inWindow = false;
            if ($closeLimitMins > $openLimitMins) {
                $inWindow = ($nowMins >= $openLimitMins && $nowMins <= $closeLimitMins);
            } else {
                // Window melewati tengah malam
                $inWindow = ($nowMins >= $openLimitMins || $nowMins <= $closeLimitMins);
            }

            if ($inWindow) {
                return $child;
            }

            // Fallback: cari sub-shift dengan selisih waktu mulai terdekat dengan jam sekarang
            $diff = abs($nowMins - $startMins);
            if ($diff > 720) {
                $diff = 1440 - $diff;
            }
            if ($diff < $closestDiff) {
                $closestDiff = $diff;
                $matched = $child;
            }
        }

        return $matched;
    }

    /**
     * Menghitung jarak antara dua titik koordinat GPS menggunakan Rumus Haversine (meter).
     *
     * @param  float  $lat1  Lintang titik pertama
     * @param  float  $lon1  Bujur titik pertama
     * @param  float  $lat2  Lintang titik kedua
     * @param  float  $lon2  Bujur titik kedua
     * @return float Jarak dalam satuan meter
     */
    private function haversine(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $R = 6371000; // Radius rata-rata bumi dalam meter
        $φ1 = deg2rad($lat1);
        $φ2 = deg2rad($lat2);
        $Δφ = deg2rad($lat2 - $lat1);
        $Δλ = deg2rad($lon2 - $lon1);

        $a = sin($Δφ / 2) ** 2 + cos($φ1) * cos($φ2) * sin($Δλ / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $R * $c;
    }

    /**
     * Menyimpan gambar Base64 (foto selfie) ke public storage disk.
     *
     * @param  string  $imgData  String Base64 gambar
     * @param  string  $baseName  Nama dasar file unik
     * @return string|null Path relatif file gambar hasil penyimpanan
     */
    private function storeBase64Image(string $imgData, string $baseName): ?string
    {
        if (! preg_match('/^data:image\/(\w+);base64,/', $imgData, $type)) {
            return null;
        }
        $imgData = substr($imgData, strpos($imgData, ',') + 1);
        $type = strtolower($type[1]); // jpeg, png, webp

        if (! in_array($type, ['jpg', 'jpeg', 'png'])) {
            return null;
        }
        $decoded = base64_decode($imgData);
        if ($decoded === false) {
            return null;
        }

        $fileName = $baseName.'.'.$type;
        Storage::disk('public')->put('selfies/'.$fileName, $decoded);

        return '/storage/selfies/'.$fileName;
    }

    private function formatPhotoUrl(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, 'data:')) {
            return $path;
        }

        return url($path);
    }

    /**
     * Memformat output record absensi agar konsisten untuk dikonsumsi frontend.
     *
     * @param  Attendance  $r  Record absensi
     * @param  bool  $withEmployee  Sertakan detail profile karyawan
     */
    private function formatRecord(Attendance $r, bool $withEmployee = false): array
    {
        $shiftName = 'Tidak Ada Shift';
        $sched = $r->relationLoaded('schedule') && $r->schedule
            ? $r->schedule
            : ($r->schedule_id ? Schedule::find($r->schedule_id) : null);
        if ($sched) {
            $shiftName = $sched->name;
        }

        if (($shiftName === 'Tidak Ada Shift' || empty($shiftName)) && $r->employee && $r->date) {
            $carbonDate = Carbon::parse($r->date);
            $resolved = AttendanceRules::resolveShiftFor($r->employee, $carbonDate);
            if ($resolved) {
                $shiftName = $resolved->name;
            }
        }

        $isIncomplete = AttendanceRules::isAttendanceIncomplete($r, $r->employee);
        $displayStatus = $isIncomplete ? 'tidak_lengkap' : $r->status;

        $data = [
            'id' => $r->id,
            'date' => $r->date?->toDateString(),
            'check_in' => $r->check_in,
            'check_out' => $r->check_out,
            'status' => $r->status,
            'display_status' => $displayStatus,
            'checkin_punctuality' => $r->checkin_punctuality,
            'effective_checkin_time' => $r->effective_checkin_time,
            'duration_min' => $r->duration_minutes_attribute ?? null,
            'latitude' => $r->latitude,
            'longitude' => $r->longitude,
            'accuracy' => $r->accuracy,
            'is_within_geofence' => $r->is_within_geofence,
            'note' => $r->note,
            'checkin_location_note' => $r->checkin_location_note,
            'checkout_location_note' => $r->checkout_location_note,
            'image_check_in' => $this->formatPhotoUrl($r->image_check_in),
            'image_check_out' => $this->formatPhotoUrl($r->image_check_out),
            'checkin_photo_url' => $this->formatPhotoUrl($r->checkin_photo_url ?? $r->image_check_in),
            'checkout_photo_url' => $this->formatPhotoUrl($r->checkout_photo_url ?? $r->image_check_out),
            'shift_name' => $shiftName,
            // ── Pulang Cepat ──────────────────────────────────────────────
            'is_early_checkout' => (bool) $r->is_early_checkout,
            'early_checkout_reason' => $r->early_checkout_reason,
            'early_checkout_status' => $r->early_checkout_status,
            'early_checkout_admin_note' => $r->early_checkout_admin_note,
            // ── Lembur ────────────────────────────────────────────────────
            'is_overtime' => (bool) $r->is_overtime,
            'overtime_minutes' => $r->overtime_minutes,
            'overtime_note' => $r->overtime_note,
        ];

        if ($withEmployee && $r->employee) {
            $data['employee'] = [
                'id' => $r->employee->id,
                'name' => $r->employee->user?->name,
                'nik_ktp' => $r->employee->nik_ktp,
                'department' => $r->employee->department?->name,
                'profile_picture' => $this->formatPhotoUrl($r->employee->user?->profile_picture),
            ];
        }

        return $data;
    }

    /**
     * GET /api/attendance/early-checkouts
     *
     * Mengambil daftar absensi yang ditandai pulang cepat (is_early_checkout = true).
     * Hanya dapat diakses oleh Administrator.
     *
     * @return JsonResponse
     */
    public function earlyCheckouts(Request $request)
    {
        $query = Attendance::with(['employee.user', 'employee.department'])
            ->where('is_early_checkout', true)
            ->orderBy('date', 'desc');

        // Filter berdasarkan status persetujuan
        if ($request->has('status') && in_array($request->query('status'), ['pending', 'approved', 'rejected'])) {
            $query->where('early_checkout_status', $request->query('status'));
        }

        // Filter bulan & tahun opsional
        if ($request->has('month') && $request->has('year')) {
            $query->whereMonth('date', (int) $request->query('month'))
                ->whereYear('date', (int) $request->query('year'));
        }

        $records = AttendanceResource::collection($query->limit(200)->get());

        return response()->json([
            'success' => true,
            'data' => $records,
        ]);
    }

    /**
     * PUT /api/attendance/{id}/early-checkout/approve
     *
     * Admin menyetujui laporan pulang cepat. Opsional: simpan catatan admin.
     *
     * @return JsonResponse
     */
    public function approveEarlyCheckout(Request $request, int $id)
    {
        $record = Attendance::findOrFail($id);

        if (! $record->is_early_checkout) {
            return response()->json([
                'success' => false,
                'message' => 'Rekaman ini bukan pulang cepat.',
            ], 422);
        }

        $record->update([
            'early_checkout_status' => 'approved',
            'early_checkout_admin_note' => $request->input('admin_note'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pulang cepat disetujui.',
            'data' => new AttendanceResource($record->fresh(['employee.user', 'employee.department'])),
        ]);
    }

    /**
     * PUT /api/attendance/{id}/early-checkout/reject
     *
     * Admin menolak laporan pulang cepat. Catatan admin WAJIB diisi.
     *
     * @return JsonResponse
     */
    public function rejectEarlyCheckout(Request $request, int $id)
    {
        $request->validate([
            'admin_note' => 'required|string|min:1|max:255',
        ], [
            'admin_note.required' => 'Catatan admin wajib diisi saat menolak pulang cepat.',
        ]);

        $record = Attendance::findOrFail($id);

        if (! $record->is_early_checkout) {
            return response()->json([
                'success' => false,
                'message' => 'Rekaman ini bukan pulang cepat.',
            ], 422);
        }

        $record->update([
            'early_checkout_status' => 'rejected',
            'early_checkout_admin_note' => $request->input('admin_note'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pulang cepat ditolak.',
            'data' => new AttendanceResource($record->fresh(['employee.user', 'employee.department'])),
        ]);
    }

    /**
     * PUT /api/attendance/overtime-note
     *
     * Memperbarui catatan lembur (overtime_note) setelah check-out berhasil.
     */
    public function updateOvertimeNote(Request $request)
    {
        $request->validate([
            'overtime_note' => 'required|string|max:150',
        ]);

        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan.'], 404);
        }

        // Cari record kehadiran hari ini (atau kemarin jika overnight shift) yang is_overtime = true
        $record = Attendance::where('employee_id', $employee->id)
            ->where('is_overtime', true)
            ->where(function ($query) {
                $query->whereDate('date', today())
                    ->orWhereDate('date', today()->subDay());
            })
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->first();

        if (! $record) {
            return response()->json([
                'success' => false,
                'message' => 'Rekaman absensi lembur tidak ditemukan atau Anda tidak terdeteksi lembur hari ini.',
            ], 404);
        }

        $record->update([
            'overtime_note' => $request->input('overtime_note'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Catatan lembur berhasil diperbarui.',
            'data' => new AttendanceResource($record),
        ]);
    }

    /**
     * GET /api/attendance
     *
     * Get paginated history of employees attendance and leave period rows.
     */
    public function adminAttendanceHistory(Request $request)
    {
        $rangeBounds = $this->parseRangeBounds($request);
        if ($rangeBounds !== null) {
            return $this->paginatedRangeHistory($request, $rangeBounds['date_from'], $rangeBounds['date_to']);
        }

        ['rows' => $rows] = $this->buildHistoryAndScheduleStats($request, false);

        // Filter by shift/schedule if provided
        if ($request->filled('schedule_id')) {
            $targetSchedId = (string) $request->query('schedule_id');
            $rows = array_values(array_filter($rows, function ($row) use ($targetSchedId) {
                return (string) ($row['schedule_id'] ?? '') === $targetSchedId;
            }));
        } elseif ($request->filled('shift_name')) {
            $targetShiftName = (string) $request->query('shift_name');
            $rows = array_values(array_filter($rows, function ($row) use ($targetShiftName) {
                return strcasecmp((string) ($row['shift_name'] ?? ''), $targetShiftName) === 0;
            }));
        }

        // Filter by status if provided
        if ($request->filled('status')) {
            $statuses = (array) $request->input('status');
            $rows = array_filter($rows, function ($row) use ($statuses) {
                $rowStatus = $row['display_status'] ?? $row['status'];

                return in_array($rowStatus, $statuses);
            });
            $rows = array_values($rows); // reset array keys
        }

        // Manual pagination
        $currentPage = LengthAwarePaginator::resolveCurrentPage() ?: 1;
        $perPage = $this->resolveHistoryPerPage($request);

        $col = collect($rows);
        $currentPageResults = $col->slice(($currentPage - 1) * $perPage, $perPage)->values();

        $paginated = new LengthAwarePaginator(
            $currentPageResults,
            $col->count(),
            $perPage,
            $currentPage,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        );

        return response()->json([
            'success' => true,
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    /**
     * GET /api/attendance/status-summary
     *
     * Get attendance counts/summary for the active filters.
     */
    public function adminStatusSummary(Request $request, AbsenceReconciliationService $absenceService)
    {
        $absenceService->reconcileOutstanding();
        $todayJakarta = today('Asia/Jakarta')->toDateString();
        $rangeBounds = $this->parseRangeBounds($request);

        if ($rangeBounds !== null) {
            if ($rangeBounds['date_from'] <= $todayJakarta && $rangeBounds['date_to'] >= $todayJakarta) {
                $absenceService->reconcileDate($todayJakarta);
            }

            return response()->json([
                'success' => true,
                'data' => $this->buildRangeStatusSummary($request, $rangeBounds['date_from'], $rangeBounds['date_to']),
            ]);
        }

        $targetCarbon = $this->resolveTargetDate($request);
        $targetDate = $targetCarbon->toDateString();
        if ($targetCarbon->isToday()) {
            $absenceService->reconcileDate($targetDate);
        }

        ['rows' => $rows, 'schedule_summary' => $scheduleSummary] = $this->buildHistoryAndScheduleStats($request, true, true);

        $hadir = 0;
        $telat = 0;
        $alpha = 0;
        $belumHadir = 0;
        $cuti = 0;
        $tidakLengkap = 0;

        foreach ($rows as $row) {
            $status = $row['display_status'] ?? $row['status'];
            if ($status === 'tidak_lengkap') {
                $tidakLengkap++;
            } elseif ($status === 'hadir') {
                $hadir++;
            } elseif ($status === 'telat') {
                $telat++;
            } elseif ($status === 'alpha') {
                $alpha++;
            } elseif ($status === 'belum_hadir') {
                $belumHadir++;
            } elseif (in_array($status, ['izin', 'sakit', 'cuti', 'cuti_khusus'])) {
                $cuti++;
            }
        }

        $totalSemua = $hadir + $telat + $tidakLengkap + $belumHadir + $alpha + $cuti;
        $alphaSummary = $this->buildAlphaSummary($rows);

        return response()->json([
            'success' => true,
            'data' => [
                'semua' => $totalSemua,
                'hadir' => $hadir,
                'terlambat' => $telat,
                'alpha' => $alpha,
                'belum_hadir' => $belumHadir,
                'cuti' => $cuti,
                'tidak_lengkap' => $tidakLengkap,
                'schedule_summary' => $scheduleSummary,
                'alpha_summary' => $alphaSummary,
            ],
        ]);
    }

    /**
     * Mem-parsing parameter date_from & date_to secara aman jika mode rentang tanggal aktif.
     *
     * @return array{date_from: string, date_to: string}|null
     */
    private function parseRangeBounds(Request $request): ?array
    {
        $rawFrom = trim((string) $request->query('date_from', ''));
        $rawTo = trim((string) $request->query('date_to', ''));
        if ($rawFrom === '' || $rawTo === '') {
            return null;
        }

        try {
            return [
                'date_from' => Carbon::parse($rawFrom, 'Asia/Jakarta')->toDateString(),
                'date_to' => Carbon::parse($rawTo, 'Asia/Jakarta')->toDateString(),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveHistoryPerPage(Request $request): int
    {
        $perPage = (int) $request->query('per_page', 20);
        if ($perPage < 1) {
            $perPage = 20;
        }
        $maxPerPage = $request->user()?->isPjOrAdmin() ? 1000 : 100;

        return min($perPage, $maxPerPage);
    }

    /**
     * Memuat daftar pegawai aktif yang masuk cakupan filter role, search, dan unit kerja
     * tanpa eager-load pivot schedules agar hemat memori pada riwayat multi-bulan.
     */
    private function loadScopedEmployees(Request $request): \Illuminate\Support\Collection
    {
        $user = $request->user();
        $userCols = ['id', 'name', 'profile_picture', 'role'];
        if (Schema::hasColumn('users', 'count_sunday_work')) {
            $userCols[] = 'count_sunday_work';
        }
        $deptCols = ['id', 'name'];
        if (Schema::hasColumn('departments', 'count_sunday_in_leave')) {
            $deptCols[] = 'count_sunday_in_leave';
        }

        $empQuery = Employee::where('status', 'active')
            ->with([
                'user:'.implode(',', $userCols),
                'department:'.implode(',', $deptCols),
                'position:id,name',
            ]);

        if ($user->isPjBagian() && ! $user->isAdmin()) {
            $deptIds = $user->getPjDepartmentIds();
            if (! empty($deptIds)) {
                $empQuery->whereIn('department_id', $deptIds);
            }
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $empQuery->where(function ($q) use ($search) {
                $q->where('nik_ktp', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('department', function ($dq) use ($search) {
                        $dq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('department_id')) {
            $empQuery->where('department_id', $request->query('department_id'));
        }

        return $empQuery->get();
    }

    /**
     * Memuat peta jadwal mingguan (work_date IS NULL) dalam bentuk array integer ringan:
     * [employee_id => [day_of_week => list<schedule_id>]].
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, array<string, array<int, int>>>
     */
    private function loadWeeklyScheduleMap(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $query = DB::table('employee_schedule')
            ->whereIn('employee_id', $employeeIds)
            ->whereNotNull('day_of_week')
            ->orderBy('id');

        if (Schema::hasColumn('employee_schedule', 'work_date')) {
            $query->whereNull('work_date');
        }

        $map = [];
        foreach ($query->get(['employee_id', 'schedule_id', 'day_of_week']) as $row) {
            if (! empty($row->schedule_id)) {
                $map[(int) $row->employee_id][(string) $row->day_of_week][] = (int) $row->schedule_id;
            }
        }

        return $map;
    }

    /**
     * Memuat peta roster harian spesifik dalam rentang tanggal: ["employee_id|Y-m-d" => schedule_id].
     *
     * @param  array<int, int>  $employeeIds
     * @return array<string, int>
     */
    private function loadRangeRosterScheduleIds(array $employeeIds, string $dateFrom, string $dateTo): array
    {
        if ($employeeIds === [] || ! Schema::hasColumn('employee_schedule', 'work_date')) {
            return [];
        }

        $rows = DB::table('employee_schedule')
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', $dateFrom)
            ->whereDate('work_date', '<=', $dateTo)
            ->whereNotNull('work_date')
            ->orderBy('id')
            ->get(['employee_id', 'schedule_id', 'work_date']);

        $map = [];
        foreach ($rows as $rr) {
            if (empty($rr->schedule_id)) {
                continue;
            }
            $wDate = substr((string) $rr->work_date, 0, 10);
            $key = $rr->employee_id.'|'.$wDate;
            if (! isset($map[$key])) {
                $map[$key] = (int) $rr->schedule_id;
            }
        }

        return $map;
    }

    private function resolveAttendanceDisplayStatusFromRaw(?string $checkIn, ?string $checkOut, ?string $status): string
    {
        if ($checkIn !== null && $checkOut === null && in_array($status, ['hadir', 'telat'], true)) {
            return 'tidak_lengkap';
        }

        return (string) ($status ?? 'alpha');
    }

    private function recordShiftBucketEntry(array &$shiftBuckets, ?object $shift, int $empId, string $category): void
    {
        $schedId = $shift->id ?? ($shift->schedule_id ?? null);
        $name = $shift->name ?? 'Reguler';
        $key = $schedId ? 'id:'.$schedId : 'name:'.strtolower($name);
        if (! isset($shiftBuckets[$key])) {
            $shiftBuckets[$key] = [
                'key' => $key,
                'schedule_id' => $schedId ? (int) $schedId : null,
                'name' => $name,
                'start_time' => $shift->start_time ?? null,
                'end_time' => $shift->end_time ?? null,
                'shift_type' => $shift->shift_type ?? 'normal',
                'employee_ids' => [],
                'checked_in_ids' => [],
                'belum_hadir_ids' => [],
                'alpha_ids' => [],
                'cuti_ids' => [],
            ];
        }

        $shiftBuckets[$key]['employee_ids'][$empId] = true;
        if ($category === 'checked_in') {
            $shiftBuckets[$key]['checked_in_ids'][$empId] = true;
        } elseif ($category === 'belum_hadir') {
            $shiftBuckets[$key]['belum_hadir_ids'][$empId] = true;
        } elseif ($category === 'alpha') {
            $shiftBuckets[$key]['alpha_ids'][$empId] = true;
        } elseif ($category === 'cuti') {
            $shiftBuckets[$key]['cuti_ids'][$empId] = true;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function finalizeScheduleItems(array $shiftBuckets): array
    {
        $scheduleItems = [];
        foreach ($shiftBuckets as $bucket) {
            $scheduledCount = count($bucket['employee_ids']);
            $cutiCount = count($bucket['cuti_ids']);
            $scheduleItems[] = [
                'key' => $bucket['key'],
                'schedule_id' => $bucket['schedule_id'],
                'name' => $bucket['name'],
                'start_time' => $bucket['start_time'],
                'end_time' => $bucket['end_time'],
                'shift_type' => $bucket['shift_type'],
                'scheduled_employees' => $scheduledCount,
                'bisa_absen' => max(0, $scheduledCount - $cutiCount),
                'checked_in' => count($bucket['checked_in_ids']),
                'belum_hadir' => count($bucket['belum_hadir_ids']),
                'alpha' => count($bucket['alpha_ids']),
                'cuti' => $cutiCount,
            ];
        }

        usort($scheduleItems, function ($a, $b) {
            $empDiff = $b['scheduled_employees'] <=> $a['scheduled_employees'];
            if ($empDiff !== 0) {
                return $empDiff;
            }

            return strcmp((string) ($a['start_time'] ?? '99:99'), (string) ($b['start_time'] ?? '99:99'));
        });

        return $scheduleItems;
    }

    /**
     * Paginasi riwayat mode rentang tanggal berbasis query ringan + hanya hydrate <= per_page baris tampil.
     */
    private function paginatedRangeHistory(Request $request, string $dateFrom, string $dateTo): JsonResponse
    {
        $currentPage = LengthAwarePaginator::resolveCurrentPage() ?: 1;
        $perPage = $this->resolveHistoryPerPage($request);

        $emptyMeta = [
            'current_page' => $currentPage,
            'last_page' => 1,
            'per_page' => $perPage,
            'total' => 0,
        ];

        if ($dateFrom > $dateTo) {
            return response()->json(['success' => true, 'data' => [], 'meta' => $emptyMeta]);
        }

        $employees = $this->loadScopedEmployees($request);
        $employeesById = $employees->keyBy('id');
        $employeeIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($employeeIds === []) {
            return response()->json(['success' => true, 'data' => [], 'meta' => $emptyMeta]);
        }

        $statuses = $request->filled('status')
            ? array_values(array_unique(array_filter(array_map('strval', (array) $request->input('status')))))
            : [];
        $hasStatusFilter = $statuses !== [];
        $includeIncomplete = in_array('tidak_lengkap', $statuses, true);
        $regularAttStatuses = array_values(array_diff($statuses, ['tidak_lengkap']));
        $leaveAllowedStatuses = array_values(array_intersect($statuses, ['cuti', 'izin', 'sakit', 'cuti_khusus']));

        $attNeedsQuery = ! $hasStatusFilter || $includeIncomplete || $regularAttStatuses !== [];
        $leaveNeedsQuery = ! $hasStatusFilter || $leaveAllowedStatuses !== [];

        if (! $attNeedsQuery && ! $leaveNeedsQuery) {
            return response()->json(['success' => true, 'data' => [], 'meta' => $emptyMeta]);
        }

        $applyStatusToAtt = static function ($query) use ($hasStatusFilter, $includeIncomplete, $regularAttStatuses): void {
            if (! $hasStatusFilter) {
                return;
            }
            $query->where(function ($q) use ($includeIncomplete, $regularAttStatuses) {
                if ($includeIncomplete) {
                    $q->orWhere(function ($iq) {
                        $iq->whereNotNull('attendance.check_in')
                            ->whereNull('attendance.check_out')
                            ->whereIn('attendance.status', ['hadir', 'telat']);
                    });
                }
                if ($regularAttStatuses !== []) {
                    $completeOnlyStatuses = array_values(array_intersect($regularAttStatuses, ['hadir', 'telat']));
                    $directStatuses = array_values(array_diff($regularAttStatuses, ['hadir', 'telat']));
                    if ($directStatuses !== []) {
                        $q->orWhereIn('attendance.status', $directStatuses);
                    }
                    if ($completeOnlyStatuses !== []) {
                        $q->orWhere(function ($cq) use ($completeOnlyStatuses) {
                            $cq->whereIn('attendance.status', $completeOnlyStatuses)
                                ->where(function ($sub) {
                                    $sub->whereNull('attendance.check_in')
                                        ->orWhereNotNull('attendance.check_out');
                                });
                        });
                    }
                }
            });
        };

        $applyLeaveOverlap = static function ($query) use ($dateFrom, $dateTo): void {
            $query->whereDate('leave_requests.start_date', '<=', $dateTo)
                ->where(function ($q) use ($dateFrom) {
                    $q->where(function ($q2) use ($dateFrom) {
                        $q2->whereNull('leave_requests.actual_end_date')
                            ->whereDate('leave_requests.end_date', '>=', $dateFrom);
                    })->orWhere(function ($q2) use ($dateFrom) {
                        $q2->whereNotNull('leave_requests.actual_end_date')
                            ->whereDate('leave_requests.actual_end_date', '>=', $dateFrom);
                    });
                });
        };

        $schedulesById = Schedule::all()->keyBy('id');
        $weeklyMap = $this->loadWeeklyScheduleMap($employeeIds);
        $rangeRosterIds = $this->loadRangeRosterScheduleIds($employeeIds, $dateFrom, $dateTo);
        $dayMap = [
            0 => 'Minggu', 1 => 'Senin', 2 => 'Selasa',
            3 => 'Rabu',   4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu',
        ];

        $hasShiftFilter = $request->filled('schedule_id') || $request->filled('shift_name');

        if (! $hasShiftFilter) {
            $attSelect = null;
            if ($attNeedsQuery) {
                $attSelect = DB::table('attendance')
                    ->join('employees', 'employees.id', '=', 'attendance.employee_id')
                    ->leftJoin('users', 'users.id', '=', 'employees.user_id')
                    ->whereNull('attendance.deleted_at')
                    ->whereIn('attendance.employee_id', $employeeIds)
                    ->whereDate('attendance.date', '>=', $dateFrom)
                    ->whereDate('attendance.date', '<=', $dateTo)
                    ->selectRaw("'attendance' as row_kind, attendance.id as record_id, DATE(attendance.date) as sort_date, COALESCE(users.name, '') as emp_name");
                $applyStatusToAtt($attSelect);
            }

            $leaveSelect = null;
            if ($leaveNeedsQuery) {
                $leaveSelect = DB::table('leave_requests')
                    ->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
                    ->leftJoin('users', 'users.id', '=', 'employees.user_id')
                    ->where('leave_requests.status', 'approved')
                    ->whereIn('leave_requests.employee_id', $employeeIds)
                    ->selectRaw("'leave' as row_kind, leave_requests.id as record_id, DATE(leave_requests.start_date) as sort_date, COALESCE(users.name, '') as emp_name");
                $applyLeaveOverlap($leaveSelect);
                if ($hasStatusFilter) {
                    $leaveSelect->whereIn('leave_requests.type', $leaveAllowedStatuses);
                }
            }

            if ($attSelect && $leaveSelect) {
                $baseSub = DB::query()->fromSub($attSelect->unionAll($leaveSelect), 'combined_history');
            } elseif ($attSelect) {
                $baseSub = DB::query()->fromSub($attSelect, 'combined_history');
            } else {
                $baseSub = DB::query()->fromSub($leaveSelect, 'combined_history');
            }

            $total = (clone $baseSub)->count();
            $pageItems = (clone $baseSub)
                ->orderBy('sort_date', 'desc')
                ->orderBy('emp_name', 'asc')
                ->orderBy('row_kind', 'asc')
                ->orderBy('record_id', 'desc')
                ->forPage($currentPage, $perPage)
                ->get()
                ->all();
        } else {
            // Mode filter shift spesifik: evaluasi tuple ringan lewat cursor agar bebas hidrasi Eloquent massal
            $targetSchedId = $request->filled('schedule_id') ? (string) $request->query('schedule_id') : null;
            $targetShiftName = ($targetSchedId === null && $request->filled('shift_name'))
                ? (string) $request->query('shift_name')
                : null;
            $matchesShift = static function (?object $shift, ?int $fallbackSchedId) use ($targetSchedId, $targetShiftName): bool {
                if ($targetSchedId !== null) {
                    return (string) ($shift?->id ?? $fallbackSchedId ?? '') === $targetSchedId;
                }

                return strcasecmp((string) ($shift?->name ?? 'Reguler'), (string) $targetShiftName) === 0;
            };

            $tuples = [];
            if ($attNeedsQuery) {
                $attCursorQuery = DB::table('attendance')
                    ->whereNull('deleted_at')
                    ->whereIn('employee_id', $employeeIds)
                    ->whereDate('date', '>=', $dateFrom)
                    ->whereDate('date', '<=', $dateTo)
                    ->select(['attendance.id', 'attendance.employee_id', 'attendance.schedule_id', 'attendance.date']);
                $applyStatusToAtt($attCursorQuery);

                foreach ($attCursorQuery->cursor() as $attRow) {
                    $empId = (int) $attRow->employee_id;
                    $dateStr = $attRow->date ? substr((string) $attRow->date, 0, 10) : '';
                    $ts = $dateStr !== '' ? strtotime($dateStr) : false;
                    $dayName = $ts !== false ? ($dayMap[(int) date('w', $ts)] ?? null) : null;
                    $schedId = $attRow->schedule_id
                        ? (int) $attRow->schedule_id
                        : (($dateStr !== '' ? ($rangeRosterIds[$empId.'|'.$dateStr] ?? null) : null)
                            ?? ($dayName ? ($weeklyMap[$empId][$dayName][0] ?? null) : null));
                    $shiftObj = $schedId ? $schedulesById->get($schedId) : null;
                    if (! $matchesShift($shiftObj, $attRow->schedule_id ? (int) $attRow->schedule_id : null)) {
                        continue;
                    }
                    $tuples[] = (object) [
                        'row_kind' => 'attendance',
                        'record_id' => (int) $attRow->id,
                        'sort_date' => $dateStr,
                        'emp_name' => (string) ($employeesById->get($empId)?->user?->name ?? ''),
                    ];
                }
            }

            if ($leaveNeedsQuery) {
                $leaveCursorQuery = DB::table('leave_requests')
                    ->where('status', 'approved')
                    ->whereIn('employee_id', $employeeIds)
                    ->select(['leave_requests.id', 'leave_requests.employee_id', 'leave_requests.start_date']);
                $applyLeaveOverlap($leaveCursorQuery);
                if ($hasStatusFilter) {
                    $leaveCursorQuery->whereIn('type', $leaveAllowedStatuses);
                }

                foreach ($leaveCursorQuery->cursor() as $leaveRow) {
                    $empId = (int) $leaveRow->employee_id;
                    $dateStr = $leaveRow->start_date ? substr((string) $leaveRow->start_date, 0, 10) : '';
                    $ts = $dateStr !== '' ? strtotime($dateStr) : false;
                    $dayName = $ts !== false ? ($dayMap[(int) date('w', $ts)] ?? null) : null;
                    $schedId = ($dateStr !== '' ? ($rangeRosterIds[$empId.'|'.$dateStr] ?? null) : null)
                        ?? ($dayName ? ($weeklyMap[$empId][$dayName][0] ?? null) : null);
                    $shiftObj = $schedId ? $schedulesById->get($schedId) : null;
                    if (! $matchesShift($shiftObj, null)) {
                        continue;
                    }
                    $tuples[] = (object) [
                        'row_kind' => 'leave',
                        'record_id' => (int) $leaveRow->id,
                        'sort_date' => $dateStr,
                        'emp_name' => (string) ($employeesById->get($empId)?->user?->name ?? ''),
                    ];
                }
            }

            usort($tuples, static function ($a, $b) {
                $dateComp = strcmp((string) $b->sort_date, (string) $a->sort_date);

                return $dateComp !== 0 ? $dateComp : strcmp((string) $a->emp_name, (string) $b->emp_name);
            });

            $total = count($tuples);
            $pageItems = array_slice($tuples, ($currentPage - 1) * $perPage, $perPage);
        }

        if ($pageItems === []) {
            $paginated = new LengthAwarePaginator([], $total, $perPage, $currentPage, [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
            ]);

            return response()->json([
                'success' => true,
                'data' => [],
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                ],
            ]);
        }

        $attPageIds = [];
        $leavePageIds = [];
        foreach ($pageItems as $item) {
            if ($item->row_kind === 'attendance') {
                $attPageIds[] = (int) $item->record_id;
            } else {
                $leavePageIds[] = (int) $item->record_id;
            }
        }

        $attModels = $attPageIds !== []
            ? Attendance::whereIn('id', $attPageIds)->with(['holiday', 'schedule'])->get()->keyBy('id')
            : collect();
        $leaveModels = $leavePageIds !== []
            ? LeaveRequest::whereIn('id', $leavePageIds)->with(['specialLeaveCategory', 'employee.department', 'employee.user'])->get()->keyBy('id')
            : collect();

        $nowRef = Carbon::now('Asia/Jakarta');
        $employeeSummaries = [];
        $formattedRows = [];

        foreach ($pageItems as $item) {
            if ($item->row_kind === 'attendance') {
                $att = $attModels->get((int) $item->record_id);
                $emp = $att ? $employeesById->get($att->employee_id) : null;
                if (! $att || ! $emp) {
                    continue;
                }
                $attDateStr = $att->date ? $att->date->toDateString() : null;
                $dayName = $att->date ? ($dayMap[$att->date->dayOfWeek] ?? null) : null;
                $effectiveShift = ($att->relationLoaded('schedule') && $att->schedule)
                    ? $att->schedule
                    : ($att->schedule_id ? $schedulesById->get($att->schedule_id) : null);
                if (! $effectiveShift) {
                    $fallbackSchedId = ($attDateStr ? ($rangeRosterIds[$emp->id.'|'.$attDateStr] ?? null) : null)
                        ?? ($dayName ? ($weeklyMap[$emp->id][$dayName][0] ?? null) : null);
                    $effectiveShift = $fallbackSchedId ? $schedulesById->get($fallbackSchedId) : null;
                }
                $employeeSummaries[$emp->id] ??= $this->formatEmployeeSummary($emp);
                $formattedRows[] = $this->formatRowFromAttendance($att, $emp, $effectiveShift, $nowRef, $employeeSummaries[$emp->id]);
            } else {
                $leave = $leaveModels->get((int) $item->record_id);
                $emp = $leave ? $employeesById->get($leave->employee_id) : null;
                if (! $leave || ! $emp) {
                    continue;
                }
                $startCarbon = Carbon::parse($leave->start_date, 'Asia/Jakarta');
                $leaveDateStr = $startCarbon->toDateString();
                $dayName = $dayMap[$startCarbon->dayOfWeek] ?? null;
                $matchingSchedId = $rangeRosterIds[$emp->id.'|'.$leaveDateStr]
                    ?? ($dayName ? ($weeklyMap[$emp->id][$dayName][0] ?? null) : null);
                $matchingShift = $matchingSchedId ? $schedulesById->get($matchingSchedId) : null;
                $employeeSummaries[$emp->id] ??= $this->formatEmployeeSummary($emp);
                $formattedRows[] = $this->formatRowFromLeave($leave, $emp, $leave->start_date, $matchingShift, 'leave_period', $employeeSummaries[$emp->id]);
            }
        }

        usort($formattedRows, static function ($a, $b) {
            $dateA = (string) (($a['row_type'] === 'leave_period' ? $a['start_date'] : $a['date']) ?? '');
            $dateB = (string) (($b['row_type'] === 'leave_period' ? $b['start_date'] : $b['date']) ?? '');
            $dateComp = strcmp($dateB, $dateA);

            return $dateComp !== 0
                ? $dateComp
                : strcmp((string) ($a['employee']['name'] ?? ''), (string) ($b['employee']['name'] ?? ''));
        });

        $paginated = new LengthAwarePaginator(
            collect($formattedRows),
            $total,
            $perPage,
            $currentPage,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        );

        return response()->json([
            'success' => true,
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    /**
     * Ringkasan status & peringkat alpha mode rentang tanggal tanpa hidrasi model Eloquent massal.
     *
     * @return array<string, mixed>
     */
    private function buildRangeStatusSummary(Request $request, string $dateFrom, string $dateTo): array
    {
        $employees = $dateFrom > $dateTo ? collect() : $this->loadScopedEmployees($request);
        $employeeCount = $employees->count();
        $employeeIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->all();

        $hadir = 0;
        $telat = 0;
        $alpha = 0;
        $belumHadir = 0;
        $cuti = 0;
        $tidakLengkap = 0;
        $totalAlpha = 0;
        $alphaEmployees = [];
        $shiftBuckets = [];
        $scheduledEmpIdsRange = [];

        if ($employeeIds !== [] && $dateFrom <= $dateTo) {
            $employeeSummaries = [];
            foreach ($employees as $empItem) {
                $employeeSummaries[$empItem->id] = $this->formatEmployeeSummary($empItem);
            }
            unset($employees);

            $schedulesById = Schedule::all()->keyBy('id');
            $weeklyMap = $this->loadWeeklyScheduleMap($employeeIds);
            $rangeRosterIds = $this->loadRangeRosterScheduleIds($employeeIds, $dateFrom, $dateTo);
            $dayMap = [
                0 => 'Minggu', 1 => 'Senin', 2 => 'Selasa',
                3 => 'Rabu',   4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu',
            ];

            $ensureEmpStats = static function (int $empId) use (&$alphaEmployees, $employeeSummaries): void {
                if (isset($alphaEmployees[$empId])) {
                    return;
                }
                $emp = $employeeSummaries[$empId];
                $alphaEmployees[$empId] = [
                    'employee_id' => $empId,
                    'name' => (string) ($emp['name'] ?? 'Tanpa Nama'),
                    'nik_ktp' => (string) ($emp['nik_ktp'] ?? '-'),
                    'department_id' => isset($emp['department_id']) ? (int) $emp['department_id'] : null,
                    'department' => (string) ($emp['department'] ?? 'Tanpa Unit'),
                    'position' => $emp['position'] ?? null,
                    'profile_picture' => $emp['profile_picture'] ?? null,
                    'alpha_count' => 0,
                    'hadir_count' => 0,
                    'terlambat_count' => 0,
                    'cuti_count' => 0,
                    'alpha_dates' => [],
                    '_alpha_date_map' => [],
                ];
            };

            $attCursor = DB::table('attendance')
                ->whereNull('deleted_at')
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('date', '>=', $dateFrom)
                ->whereDate('date', '<=', $dateTo)
                ->select(['employee_id', 'schedule_id', 'date', 'check_in', 'check_out', 'status'])
                ->cursor();

            foreach ($attCursor as $att) {
                $empId = (int) $att->employee_id;
                if (! isset($employeeSummaries[$empId])) {
                    continue;
                }

                $displayStatus = $this->resolveAttendanceDisplayStatusFromRaw(
                    $att->check_in,
                    $att->check_out,
                    $att->status
                );

                if ($displayStatus === 'tidak_lengkap') {
                    $tidakLengkap++;
                } elseif ($displayStatus === 'hadir') {
                    $hadir++;
                } elseif ($displayStatus === 'telat') {
                    $telat++;
                } elseif ($displayStatus === 'alpha') {
                    $alpha++;
                } elseif ($displayStatus === 'belum_hadir') {
                    $belumHadir++;
                } elseif (in_array($displayStatus, ['izin', 'sakit', 'cuti', 'cuti_khusus'], true)) {
                    $cuti++;
                }

                $dateStr = $att->date ? substr((string) $att->date, 0, 10) : '';
                $ensureEmpStats($empId);

                if ($displayStatus === 'alpha') {
                    $skipAlphaDup = $dateStr !== '' && isset($alphaEmployees[$empId]['_alpha_date_map'][$dateStr]);
                    if (! $skipAlphaDup) {
                        if ($dateStr !== '') {
                            $alphaEmployees[$empId]['_alpha_date_map'][$dateStr] = true;
                            $alphaEmployees[$empId]['alpha_dates'][] = $dateStr;
                        }
                        $alphaEmployees[$empId]['alpha_count']++;
                        $totalAlpha++;
                    }
                } elseif ($displayStatus === 'hadir') {
                    $alphaEmployees[$empId]['hadir_count']++;
                } elseif ($displayStatus === 'telat') {
                    $alphaEmployees[$empId]['terlambat_count']++;
                } elseif (in_array($displayStatus, ['izin', 'sakit', 'cuti', 'cuti_khusus'], true)) {
                    $alphaEmployees[$empId]['cuti_count']++;
                }

                $ts = $dateStr !== '' ? strtotime($dateStr) : false;
                $dayName = $ts !== false ? ($dayMap[(int) date('w', $ts)] ?? null) : null;
                $effectiveSchedId = $att->schedule_id
                    ? (int) $att->schedule_id
                    : (($dateStr !== '' ? ($rangeRosterIds[$empId.'|'.$dateStr] ?? null) : null)
                        ?? ($dayName ? ($weeklyMap[$empId][$dayName][0] ?? null) : null));
                $effectiveShift = $effectiveSchedId ? $schedulesById->get($effectiveSchedId) : null;

                $scheduledEmpIdsRange[$empId] = true;
                $this->recordShiftBucketEntry(
                    $shiftBuckets,
                    $effectiveShift,
                    $empId,
                    $displayStatus === 'alpha' ? 'alpha' : 'checked_in'
                );
            }

            $leaveCursor = DB::table('leave_requests')
                ->where('status', 'approved')
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('start_date', '<=', $dateTo)
                ->where(function ($q) use ($dateFrom) {
                    $q->where(function ($q2) use ($dateFrom) {
                        $q2->whereNull('actual_end_date')
                            ->whereDate('end_date', '>=', $dateFrom);
                    })->orWhere(function ($q2) use ($dateFrom) {
                        $q2->whereNotNull('actual_end_date')
                            ->whereDate('actual_end_date', '>=', $dateFrom);
                    });
                })
                ->select(['employee_id', 'type', 'start_date'])
                ->cursor();

            foreach ($leaveCursor as $leave) {
                $empId = (int) $leave->employee_id;
                if (! isset($employeeSummaries[$empId])) {
                    continue;
                }

                if (in_array($leave->type, ['izin', 'sakit', 'cuti', 'cuti_khusus'], true)) {
                    $cuti++;
                    $ensureEmpStats($empId);
                    $alphaEmployees[$empId]['cuti_count']++;
                }

                $leaveDateStr = $leave->start_date ? substr((string) $leave->start_date, 0, 10) : '';
                $ts = $leaveDateStr !== '' ? strtotime($leaveDateStr) : false;
                $dayName = $ts !== false ? ($dayMap[(int) date('w', $ts)] ?? null) : null;
                $matchingSchedId = ($leaveDateStr !== '' ? ($rangeRosterIds[$empId.'|'.$leaveDateStr] ?? null) : null)
                    ?? ($dayName ? ($weeklyMap[$empId][$dayName][0] ?? null) : null);
                $matchingShift = $matchingSchedId ? $schedulesById->get($matchingSchedId) : null;

                $scheduledEmpIdsRange[$empId] = true;
                if ($matchingShift) {
                    $this->recordShiftBucketEntry($shiftBuckets, $matchingShift, $empId, 'cuti');
                }
            }
        }

        $terjadwalDaily = count($scheduledEmpIdsRange);
        $scheduleItems = $this->finalizeScheduleItems($shiftBuckets);

        return [
            'semua' => $hadir + $telat + $tidakLengkap + $belumHadir + $alpha + $cuti,
            'hadir' => $hadir,
            'terlambat' => $telat,
            'alpha' => $alpha,
            'belum_hadir' => $belumHadir,
            'cuti' => $cuti,
            'tidak_lengkap' => $tidakLengkap,
            'schedule_summary' => [
                'mode' => 'range',
                'date' => null,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'total_pegawai_aktif' => $employeeCount,
                'terjadwal' => $terjadwalDaily,
                'cuti_terjadwal' => 0,
                'bisa_absen' => $terjadwalDaily,
                'libur_atau_tanpa_jadwal' => max(0, $employeeCount - $terjadwalDaily),
                'schedule_count' => count($scheduleItems),
                'schedules' => $scheduleItems,
            ],
            'alpha_summary' => $this->finalizeAlphaSummary($alphaEmployees, $totalAlpha),
        ];
    }

    /**
     * Menyusun peringkat pegawai (akun) dan unit kerja dengan jumlah alpha terbanyak
     * dari baris riwayat pada periode & filter yang aktif.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function buildAlphaSummary(array $rows): array
    {
        $employees = [];
        $totalAlpha = 0;

        foreach ($rows as $row) {
            $emp = $row['employee'] ?? null;
            if (! is_array($emp) || empty($emp['id'])) {
                continue;
            }

            $empId = (int) $emp['id'];
            if (! isset($employees[$empId])) {
                $employees[$empId] = [
                    'employee_id' => $empId,
                    'name' => (string) ($emp['name'] ?? 'Tanpa Nama'),
                    'nik_ktp' => (string) ($emp['nik_ktp'] ?? '-'),
                    'department_id' => isset($emp['department_id']) ? (int) $emp['department_id'] : null,
                    'department' => (string) ($emp['department'] ?? 'Tanpa Unit'),
                    'position' => $emp['position'] ?? null,
                    'profile_picture' => $emp['profile_picture'] ?? null,
                    'alpha_count' => 0,
                    'hadir_count' => 0,
                    'terlambat_count' => 0,
                    'cuti_count' => 0,
                    'alpha_dates' => [],
                    '_alpha_date_map' => [],
                ];
            }

            $status = $row['display_status'] ?? ($row['status'] ?? null);
            if ($status === 'alpha') {
                $dateStr = ! empty($row['date']) ? (string) $row['date'] : '';
                if ($dateStr !== '') {
                    if (isset($employees[$empId]['_alpha_date_map'][$dateStr])) {
                        continue;
                    }
                    $employees[$empId]['_alpha_date_map'][$dateStr] = true;
                    $employees[$empId]['alpha_dates'][] = $dateStr;
                }
                $employees[$empId]['alpha_count']++;
                $totalAlpha++;
            } elseif ($status === 'hadir') {
                $employees[$empId]['hadir_count']++;
            } elseif ($status === 'telat') {
                $employees[$empId]['terlambat_count']++;
            } elseif (in_array($status, ['izin', 'sakit', 'cuti', 'cuti_khusus'], true)) {
                $employees[$empId]['cuti_count']++;
            }
        }

        return $this->finalizeAlphaSummary($employees, $totalAlpha);
    }

    /**
     * Mengurutkan dan merangkum daftar akun/unit dengan jumlah alpha > 0.
     *
     * @param  array<int, array<string, mixed>>  $employees
     * @return array<string, mixed>
     */
    private function finalizeAlphaSummary(array $employees, int $totalAlpha): array
    {
        $alphaEmployees = array_values(array_filter($employees, fn (array $e) => $e['alpha_count'] > 0));

        usort($alphaEmployees, function (array $a, array $b) {
            if ($b['alpha_count'] !== $a['alpha_count']) {
                return $b['alpha_count'] <=> $a['alpha_count'];
            }

            return strcasecmp($a['name'], $b['name']);
        });

        $departments = [];
        foreach ($alphaEmployees as &$empEntry) {
            rsort($empEntry['alpha_dates']);
            unset($empEntry['_alpha_date_map']);

            $deptKey = $empEntry['department_id'] !== null
                ? 'id_' . $empEntry['department_id']
                : 'name_' . strtolower($empEntry['department']);

            if (! isset($departments[$deptKey])) {
                $departments[$deptKey] = [
                    'department_id' => $empEntry['department_id'],
                    'department' => $empEntry['department'],
                    'alpha_count' => 0,
                    'employee_count' => 0,
                    'top_employee_name' => $empEntry['name'],
                    'top_employee_alpha' => $empEntry['alpha_count'],
                ];
            }

            $departments[$deptKey]['alpha_count'] += $empEntry['alpha_count'];
            $departments[$deptKey]['employee_count']++;
        }
        unset($empEntry);

        $topDepartments = array_values($departments);
        usort($topDepartments, function (array $a, array $b) {
            if ($b['alpha_count'] !== $a['alpha_count']) {
                return $b['alpha_count'] <=> $a['alpha_count'];
            }
            if ($b['employee_count'] !== $a['employee_count']) {
                return $b['employee_count'] <=> $a['employee_count'];
            }

            return strcasecmp($a['department'], $b['department']);
        });

        return [
            'total_alpha' => $totalAlpha,
            'affected_employees' => count($alphaEmployees),
            'affected_departments' => count($topDepartments),
            'top_employees' => array_slice($alphaEmployees, 0, 500),
            'top_departments' => $topDepartments,
        ];
    }

    /**
     * Helper harian untuk menyusun baris riwayat absensi sekaligus ringkasan jadwal shift yang tersedia.
     *
     * @return array{rows: array<int, array<string, mixed>>, schedule_summary: array<string, mixed>}
     */
    private function buildHistoryAndScheduleStats(Request $request, bool $withScheduleStats = true, bool $forSummaryOnly = false): array
    {
        $employees = $this->loadScopedEmployees($request);
        $employeeIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->all();
        $carbonDate = $this->resolveTargetDate($request);
        $resolvedDailyDate = $carbonDate->toDateString();

        $rows = [];
        $shiftBuckets = [];
        $terjadwalDaily = 0;
        $cutiDaily = 0;
        $liburOrUnscheduledDaily = 0;

        if ($employeeIds !== []) {
            $schedulesById = Schedule::with('children')->get()->keyBy('id');
            $weeklyMap = $this->loadWeeklyScheduleMap($employeeIds);

            $employeeSummaries = [];
            foreach ($employees as $empItem) {
                $employeeSummaries[$empItem->id] = $this->formatEmployeeSummary($empItem);
            }

            $dayMap = [
                0 => 'Minggu', 1 => 'Senin', 2 => 'Selasa',
                3 => 'Rabu',   4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu',
            ];
            $nowRef = Carbon::now('Asia/Jakarta');
            $targetDate = $resolvedDailyDate;
            $dayName = $dayMap[$carbonDate->dayOfWeek];

            // Fetch attendances for this single date (gabungkan row check_in & check_out jika terpisah)
            $attList = Attendance::whereIn('employee_id', $employeeIds)
                ->whereDate('date', $targetDate)
                ->with(['holiday', 'schedule'])
                ->orderBy('id', 'asc')
                ->get()
                ->groupBy('employee_id');

            $attendances = collect();
            foreach ($attList as $empId => $attGroup) {
                if ($attGroup->count() === 1) {
                    $attendances->put($empId, $attGroup->first());
                } else {
                    $checkInRow = $attGroup->first(fn ($a) => ! empty($a->check_in));
                    $checkOutRow = $attGroup->first(fn ($a) => ! empty($a->check_out));

                    if ($checkInRow && $checkOutRow && $checkInRow->id !== $checkOutRow->id) {
                        $merged = clone $checkOutRow;
                        $merged->check_in = $checkInRow->check_in;
                        $merged->image_check_in = $checkInRow->image_check_in;
                        $merged->checkin_photo_url = $checkInRow->checkin_photo_url ?? $checkInRow->image_check_in;
                        $merged->checkin_latitude = $checkInRow->checkin_latitude ?? $checkInRow->latitude;
                        $merged->checkin_longitude = $checkInRow->checkin_longitude ?? $checkInRow->longitude;
                        $merged->checkin_distance_meters = $checkInRow->checkin_distance_meters;
                        $merged->checkin_location_note = $checkInRow->checkin_location_note;
                        $attendances->put($empId, $merged);
                    } else {
                        $best = $attGroup->sortBy(function ($a) {
                            if (! empty($a->check_in) && ! empty($a->check_out)) {
                                return 1;
                            }
                            if (! empty($a->check_in)) {
                                return 2;
                            }
                            if (! empty($a->check_out)) {
                                return 3;
                            }

                            return 4;
                        })->first();
                        $attendances->put($empId, $best);
                    }
                }
            }

            // Pre-fetch roster tanggal spesifik (work_date) untuk tanggal yang dipilih
            $dateRosterMap = collect();
            if (Schema::hasColumn('employee_schedule', 'work_date')) {
                $dateRosterMap = DB::table('employee_schedule')
                    ->whereIn('employee_id', $employeeIds)
                    ->whereDate('work_date', $targetDate)
                    ->whereNotNull('work_date')
                    ->get(['employee_id', 'schedule_id'])
                    ->groupBy('employee_id');
            }

            // Fetch approved leaves overlapping this single date
            $leaves = LeaveRequest::where('status', 'approved')
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('start_date', '<=', $targetDate)
                ->where(function ($q) use ($targetDate) {
                    $q->where(function ($q2) use ($targetDate) {
                        $q2->whereNull('actual_end_date')
                            ->whereDate('end_date', '>=', $targetDate);
                    })->orWhere(function ($q2) use ($targetDate) {
                        $q2->whereNotNull('actual_end_date')
                            ->whereDate('actual_end_date', '>=', $targetDate);
                    });
                })
                ->with(['specialLeaveCategory', 'employee.department', 'employee.user'])
                ->get()
                ->keyBy('employee_id');

            $holiday = AttendanceRules::holidayOn($carbonDate);
            $holidayAssignedSet = $holiday
                ? HolidayWorkAssignment::where('holiday_id', $holiday->id)->pluck('employee_id')->flip()
                : collect();

            // For Alpha/Belum Hadir calculation limits
            $firstAttDate = Attendance::min('date');
            $systemStartDate = $firstAttDate ? Carbon::parse($firstAttDate, 'Asia/Jakarta')->startOfDay() : today('Asia/Jakarta');
            $today = Carbon::today('Asia/Jakarta');
            $limitDate = $carbonDate->gt($today) ? $today : $carbonDate;

            foreach ($employees as $emp) {
                $dailySched = $this->resolveDailyScheduleForHistory(
                    $emp,
                    $carbonDate,
                    $dayName,
                    $dateRosterMap,
                    $schedulesById,
                    $weeklyMap
                );
                $matchingShift = $dailySched['primary_shift'];
                $hasShift = $dailySched['has_working_shift'];

                if ($holiday && ! $holidayAssignedSet->has($emp->id) && ! $attendances->has($emp->id)) {
                    $hasShift = false;
                }

                if ($attendances->has($emp->id)) {
                    $att = $attendances->get($emp->id);
                    $effectiveShift = ($att->relationLoaded('schedule') && $att->schedule)
                        ? $att->schedule
                        : $matchingShift;
                    $formattedRow = $forSummaryOnly
                        ? $this->formatSummaryRowFromAttendance($att, $emp, $effectiveShift, $nowRef, $employeeSummaries[$emp->id])
                        : $this->formatRowFromAttendance($att, $emp, $effectiveShift, $nowRef, $employeeSummaries[$emp->id]);
                    $rows[] = $formattedRow;

                    $terjadwalDaily++;
                    if ($withScheduleStats) {
                        $rowStat = $formattedRow['display_status'] ?? $formattedRow['status'];
                        $cat = in_array($rowStat, ['izin', 'sakit', 'cuti', 'cuti_khusus'], true)
                            ? 'cuti'
                            : ($rowStat === 'alpha' ? 'alpha' : 'checked_in');
                        if ($cat === 'cuti') {
                            $cutiDaily++;
                        }
                        $this->recordShiftBucketEntry($shiftBuckets, $effectiveShift, $emp->id, $cat);
                    }
                } elseif ($leaves->has($emp->id)) {
                    $leave = $leaves->get($emp->id);
                    $rows[] = $forSummaryOnly
                        ? [
                            'id' => 'leave_'.$leave->id,
                            'employee_id' => $emp->id,
                            'date' => $targetDate,
                            'status' => $leave->type,
                            'employee' => $employeeSummaries[$emp->id],
                        ]
                        : $this->formatRowFromLeave($leave, $emp, $targetDate, $matchingShift, 'daily', $employeeSummaries[$emp->id]);

                    if ($hasShift) {
                        $terjadwalDaily++;
                        $cutiDaily++;
                        if ($withScheduleStats) {
                            $this->recordShiftBucketEntry($shiftBuckets, $matchingShift, $emp->id, 'cuti');
                        }
                    } else {
                        $liburOrUnscheduledDaily++;
                    }
                } else {
                    if (! $hasShift) {
                        $liburOrUnscheduledDaily++;
                        continue;
                    }

                    $terjadwalDaily++;

                    if ($carbonDate->lte($limitDate) && $carbonDate->gte($systemStartDate)) {
                        $status = 'alpha';
                        $note = 'Tidak Hadir Tanpa Keterangan'.($holiday ? ' (Mangkir Penugasan)' : '');

                        if ($carbonDate->isToday() && $matchingShift && ! empty($matchingShift->start_time) && ! empty($matchingShift->end_time)) {
                            $shiftStart = AttendanceRules::normalizeTimeString($matchingShift->start_time, '08:30:00');
                            $shiftEnd = AttendanceRules::normalizeTimeString($matchingShift->end_time, '17:00:00');
                            $shiftStartCarbon = Carbon::today('Asia/Jakarta')->setTimeFromTimeString($shiftStart);

                            $resolvedCloseTime = ! empty($matchingShift->checkin_window_end_time)
                                ? AttendanceRules::normalizeTimeString($matchingShift->checkin_window_end_time, '')
                                : '';
                            if ($resolvedCloseTime === '') {
                                $startCarbon = Carbon::parse($targetDate.' '.$shiftStart, 'Asia/Jakarta');
                                $endCarbon = Carbon::parse($targetDate.' '.$shiftEnd, 'Asia/Jakarta');
                                if ($endCarbon->lte($startCarbon)) {
                                    $endCarbon->addDay();
                                }
                                $half = (int) ($startCarbon->diffInMinutes($endCarbon) / 2);
                                $closeLimitCarbon = $startCarbon->copy()->addMinutes($half);
                            } else {
                                $closeLimitCarbon = Carbon::today('Asia/Jakarta')->setTimeFromTimeString($resolvedCloseTime);
                                if ($closeLimitCarbon->lte($shiftStartCarbon)) {
                                    $closeLimitCarbon->addDay();
                                }
                            }

                            if ($nowRef->lte($closeLimitCarbon)) {
                                $status = 'belum_hadir';
                                $note = 'Belum Absen Masuk';
                            }
                        } elseif ($carbonDate->isToday()) {
                            $status = 'belum_hadir';
                            $note = 'Belum Absen Masuk';
                        }

                        $rows[] = $forSummaryOnly
                            ? [
                                'id' => null,
                                'employee_id' => $emp->id,
                                'date' => $targetDate,
                                'status' => $status,
                                'employee' => $employeeSummaries[$emp->id],
                            ]
                            : $this->formatRowForAbsent($emp, $targetDate, $status, $note, $matchingShift, $employeeSummaries[$emp->id]);

                        if ($withScheduleStats) {
                            $this->recordShiftBucketEntry(
                                $shiftBuckets,
                                $matchingShift,
                                $emp->id,
                                $status === 'belum_hadir' ? 'belum_hadir' : 'alpha'
                            );
                        }
                    } elseif ($withScheduleStats) {
                        $this->recordShiftBucketEntry($shiftBuckets, $matchingShift, $emp->id, 'belum_hadir');
                    }
                }
            }
        }

        if (! $forSummaryOnly) {
            usort($rows, function ($a, $b) {
                $dateA = (string) (($a['row_type'] === 'leave_period' ? $a['start_date'] : $a['date']) ?? '');
                $dateB = (string) (($b['row_type'] === 'leave_period' ? $b['start_date'] : $b['date']) ?? '');

                $dateComp = strcmp($dateB, $dateA);
                if ($dateComp !== 0) {
                    return $dateComp;
                }

                return strcmp((string) ($a['employee']['name'] ?? ''), (string) ($b['employee']['name'] ?? ''));
            });
        }

        $scheduleItems = $withScheduleStats ? $this->finalizeScheduleItems($shiftBuckets) : [];

        return [
            'rows' => $rows,
            'schedule_summary' => [
                'mode' => 'daily',
                'date' => $resolvedDailyDate,
                'date_from' => null,
                'date_to' => null,
                'total_pegawai_aktif' => $employees->count(),
                'terjadwal' => $terjadwalDaily,
                'cuti_terjadwal' => $cutiDaily,
                'bisa_absen' => max(0, $terjadwalDaily - $cutiDaily),
                'libur_atau_tanpa_jadwal' => $liburOrUnscheduledDaily,
                'schedule_count' => count($scheduleItems),
                'schedules' => $scheduleItems,
            ],
        ];
    }

    /**
     * Mem-parsing parameter query ?date= menjadi Carbon Asia/Jakarta yang aman (fallback hari ini).
     */
    private function resolveTargetDate(Request $request): Carbon
    {
        $rawDate = $request->filled('date') ? trim((string) $request->query('date')) : '';
        if ($rawDate !== '') {
            try {
                return Carbon::parse($rawDate, 'Asia/Jakarta')->startOfDay();
            } catch (\Throwable) {
                // Fallback ke hari ini bila format tanggal query tidak valid.
            }
        }

        return today('Asia/Jakarta')->startOfDay();
    }

    /**
     * Menentukan jadwal aktif pegawai pada satu tanggal (Roster work_date -> Mingguan day_of_week -> Sub-shift anak).
     *
     * @param  array<int, array<string, array<int, int>>>  $weeklyMap
     * @return array{has_working_shift: bool, primary_shift: ?Schedule}
     */
    private function resolveDailyScheduleForHistory(
        Employee $emp,
        Carbon $carbonDate,
        string $dayName,
        \Illuminate\Support\Collection $dateRosterMap,
        \Illuminate\Support\Collection $schedulesById,
        array $weeklyMap = []
    ): array {
        $isOffName = static function (?string $name): bool {
            $uName = strtoupper((string) $name);

            return $uName !== ''
                && (str_contains($uName, 'LIBUR') || str_contains($uName, 'LJ') || str_contains($uName, 'OFF'));
        };

        $expandCandidate = static function (?Schedule $sched) use ($carbonDate, $emp, $isOffName): array {
            if (! $sched || $isOffName($sched->name)) {
                return [];
            }

            if ($sched->parent_id === null && $sched->relationLoaded('children') && $sched->children->isNotEmpty()) {
                $children = AttendanceRules::selectChildrenForDate(
                    $sched->children,
                    $carbonDate,
                    $emp,
                    (string) ($sched->name ?? '')
                );

                return array_values(array_filter($children, fn ($c) => ! $isOffName($c->name)));
            }

            return [$sched];
        };

        // Prioritas 1: Roster tanggal spesifik (work_date)
        $dateRows = $dateRosterMap->get($emp->id);
        if ($dateRows && $dateRows->isNotEmpty()) {
            $expanded = [];
            foreach ($dateRows as $rRow) {
                if (empty($rRow->schedule_id)) {
                    continue;
                }
                $schedModel = $schedulesById->get($rRow->schedule_id);
                foreach ($expandCandidate($schedModel) as $leaf) {
                    $expanded[] = $leaf;
                }
            }

            return [
                'has_working_shift' => $expanded !== [],
                'primary_shift' => $expanded[0] ?? null,
            ];
        }

        // Prioritas 2: Jadwal mingguan (day_of_week) dari peta ringan
        $weeklySchedIds = $weeklyMap[$emp->id][$dayName] ?? [];
        if ($weeklySchedIds !== []) {
            $expanded = [];
            foreach ($weeklySchedIds as $schedId) {
                $schedModel = $schedulesById->get($schedId);
                foreach ($expandCandidate($schedModel) as $leaf) {
                    $expanded[] = $leaf;
                }
            }

            return [
                'has_working_shift' => $expanded !== [],
                'primary_shift' => $expanded[0] ?? null,
            ];
        }

        return [
            'has_working_shift' => false,
            'primary_shift' => null,
        ];
    }

    /**
     * Menghitung status tampilan dan status shift berjalan satu baris attendance.
     *
     * @return array{display_status: string, is_shift_ongoing: bool}
     */
    private function resolveAttendanceDisplayState($att, $emp, $matchingShift, ?Carbon $referenceTime = null): array
    {
        $hasMissingCheckout = $att->check_in !== null
            && $att->check_out === null
            && in_array($att->status, ['hadir', 'telat'], true);
        $isShiftEndedIncomplete = $hasMissingCheckout
            ? AttendanceRules::isAttendanceIncomplete($att, $emp, $referenceTime, $matchingShift)
            : false;

        return [
            'display_status' => ($isShiftEndedIncomplete || $hasMissingCheckout) ? 'tidak_lengkap' : $att->status,
            'is_shift_ongoing' => $hasMissingCheckout && ! $isShiftEndedIncomplete,
        ];
    }

    private function formatSummaryRowFromAttendance($att, $emp, $matchingShift, ?Carbon $referenceTime = null, ?array $cachedEmployee = null): array
    {
        $state = $this->resolveAttendanceDisplayState($att, $emp, $matchingShift, $referenceTime);

        return [
            'id' => $att->id,
            'employee_id' => $emp->id,
            'date' => $att->date ? $att->date->toDateString() : null,
            'status' => $att->status,
            'display_status' => $state['display_status'],
            'employee' => $cachedEmployee ?? $this->formatEmployeeSummary($emp),
        ];
    }

    private function formatRowFromAttendance($att, $emp, $matchingShift, ?Carbon $referenceTime = null, ?array $cachedEmployee = null)
    {
        $state = $this->resolveAttendanceDisplayState($att, $emp, $matchingShift, $referenceTime);
        $displayStatus = $state['display_status'];
        $isShiftOngoing = $state['is_shift_ongoing'];

        return [
            'id' => $att->id,
            'employee_id' => $emp->id,
            'date' => $att->date ? $att->date->toDateString() : null,
            'check_in' => $att->check_in,
            'check_out' => $att->check_out,
            'status' => $att->status,
            'display_status' => $displayStatus,
            'is_shift_ongoing' => $isShiftOngoing,
            'duration_min' => $att->duration_minutes,
            'latitude' => $att->latitude,
            'longitude' => $att->longitude,
            'accuracy' => $att->accuracy,
            'is_within_geofence' => (bool) $att->is_within_geofence,
            'note' => (in_array($displayStatus, ['hadir', 'telat']) && $att->note && str_starts_with($att->note, 'Masa ')) ? null : $att->note,
            'checkin_location_note' => $att->checkin_location_note,
            'checkout_location_note' => $att->checkout_location_note,
            'checkin_photo_url' => $this->formatPhotoUrl($att->checkin_photo_url ?? $att->image_check_in),
            'checkout_photo_url' => $this->formatPhotoUrl($att->checkout_photo_url ?? $att->image_check_out),
            'image_check_in' => $this->formatPhotoUrl($att->image_check_in),
            'image_check_out' => $this->formatPhotoUrl($att->image_check_out),
            'checkin_latitude' => $att->checkin_latitude,
            'checkin_longitude' => $att->checkin_longitude,
            'checkout_latitude' => $att->checkout_latitude,
            'checkout_longitude' => $att->checkout_longitude,
            'checkin_distance_meters' => $att->checkin_distance_meters,
            'checkout_distance_meters' => $att->checkout_distance_meters,
            'schedule_id' => $matchingShift?->id ?? $att->schedule_id,
            'shift_name' => $matchingShift ? $matchingShift->name : 'Reguler',
            'shift_type' => $matchingShift ? ($matchingShift->shift_type ?? 'normal') : 'normal',
            'shift_start_time' => $matchingShift?->start_time,
            'shift_end_time' => $matchingShift?->end_time,
            'is_dinas_luar' => (bool) $att->is_dinas_luar,
            'is_holiday_work' => (bool) $att->is_holiday_work,
            'holiday' => $att->relationLoaded('holiday') && $att->holiday ? $att->holiday->name : ($att->holiday ? $att->holiday->name : null),
            'row_type' => 'daily',
            'employee' => $cachedEmployee ?? $this->formatEmployeeSummary($emp),
        ];
    }

    private function formatRowFromLeave($leave, $emp, $date, $matchingShift, $rowType, ?array $cachedEmployee = null)
    {
        return [
            'id' => 'leave_'.$leave->id,
            'employee_id' => $emp->id,
            'date' => $date instanceof Carbon ? $date->toDateString() : $date,
            'start_date' => $leave->start_date ? $leave->start_date->toDateString() : null,
            'end_date' => $leave->end_date ? $leave->end_date->toDateString() : null,
            'days' => $leave->days_count,
            'check_in' => null,
            'check_out' => null,
            'status' => $leave->type, // cuti, izin, sakit, cuti_khusus
            'duration_min' => null,
            'latitude' => null,
            'longitude' => null,
            'accuracy' => null,
            'is_within_geofence' => false,
            'note' => $leave->reason,
            'checkin_location_note' => null,
            'checkout_location_note' => null,
            'checkin_photo_url' => null,
            'checkout_photo_url' => null,
            'image_check_in' => null,
            'image_check_out' => null,
            'checkin_latitude' => null,
            'checkin_longitude' => null,
            'checkout_latitude' => null,
            'checkout_longitude' => null,
            'checkin_distance_meters' => null,
            'checkout_distance_meters' => null,
            'schedule_id' => $matchingShift?->id,
            'shift_name' => $matchingShift ? $matchingShift->name : 'Reguler',
            'shift_type' => $matchingShift ? ($matchingShift->shift_type ?? 'normal') : 'normal',
            'shift_start_time' => $matchingShift?->start_time,
            'shift_end_time' => $matchingShift?->end_time,
            'is_holiday_work' => false,
            'holiday' => null,
            'row_type' => $rowType,
            'employee' => $cachedEmployee ?? $this->formatEmployeeSummary($emp),
        ];
    }

    private function formatRowForAbsent($emp, $date, $status, $note, $matchingShift, ?array $cachedEmployee = null)
    {
        return [
            'id' => null,
            'employee_id' => $emp->id,
            'date' => $date,
            'check_in' => null,
            'check_out' => null,
            'status' => $status,
            'duration_min' => null,
            'latitude' => null,
            'longitude' => null,
            'accuracy' => null,
            'is_within_geofence' => false,
            'note' => $note,
            'checkin_location_note' => null,
            'checkout_location_note' => null,
            'checkin_photo_url' => null,
            'checkout_photo_url' => null,
            'image_check_in' => null,
            'image_check_out' => null,
            'checkin_latitude' => null,
            'checkin_longitude' => null,
            'checkout_latitude' => null,
            'checkout_longitude' => null,
            'checkin_distance_meters' => null,
            'checkout_distance_meters' => null,
            'schedule_id' => $matchingShift?->id,
            'shift_name' => $matchingShift ? $matchingShift->name : 'Reguler',
            'shift_type' => $matchingShift ? ($matchingShift->shift_type ?? 'normal') : 'normal',
            'shift_start_time' => $matchingShift?->start_time,
            'shift_end_time' => $matchingShift?->end_time,
            'is_holiday_work' => false,
            'holiday' => null,
            'row_type' => 'daily',
            'employee' => $cachedEmployee ?? $this->formatEmployeeSummary($emp),
        ];
    }

    private function formatEmployeeSummary(Employee $emp): array
    {
        return [
            'id' => $emp->id,
            'name' => $emp->user?->name,
            'nik_ktp' => $emp->nik_ktp,
            'department_id' => $emp->department_id,
            'department' => $emp->department?->name,
            'position' => $emp->position?->name,
            'profile_picture' => $this->formatPhotoUrl($emp->user?->profile_picture),
        ];
    }

    /**
     * GET /api/attendance/overtimes
     *
     * Mengambil daftar lembur pegawai (is_overtime = true) dengan paginasi.
     */
    public function overtimes(Request $request)
    {
        $status = $request->query('status', 'pending');

        $dateFrom = $request->query('date_from', now()->startOfMonth()->toDateString());
        $dateTo = $request->query('date_to', now()->endOfMonth()->toDateString());

        $query = Attendance::where('is_overtime', true)
            ->with(['employee.user', 'employee.department'])
            ->whereBetween('date', [$dateFrom, $dateTo]);

        if (in_array($status, ['pending', 'approved', 'rejected'])) {
            $query->where('overtime_status', $status);
        }

        if ($request->filled('department_id')) {
            $query->whereHas('employee', function ($q) use ($request) {
                $q->where('department_id', $request->query('department_id'));
            });
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->whereHas('employee', function ($q) use ($search) {
                $q->where('nik_ktp', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $query->orderBy('date', 'desc');

        $perPage = (int) $request->query('per_page', 20);
        if ($perPage < 1) {
            $perPage = 20;
        }
        if ($perPage > 100) {
            $perPage = 100;
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => AttendanceResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * GET /api/attendance/overtimes/summary
     *
     * Mengambil ringkasan data statistik lembur berdasarkan filter yang dipilih.
     */
    public function overtimesSummary(Request $request)
    {
        $dateFrom = $request->query('date_from', now()->startOfMonth()->toDateString());
        $dateTo = $request->query('date_to', now()->endOfMonth()->toDateString());

        $baseQuery = Attendance::where('is_overtime', true)
            ->whereBetween('date', [$dateFrom, $dateTo]);

        if ($request->filled('department_id')) {
            $baseQuery->whereHas('employee', function ($q) use ($request) {
                $q->where('department_id', $request->query('department_id'));
            });
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $baseQuery->whereHas('employee', function ($q) use ($search) {
                $q->where('nik_ktp', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $pending = (clone $baseQuery)->where('overtime_status', 'pending')->count();
        $approved = (clone $baseQuery)->where('overtime_status', 'approved')->count();
        $rejected = (clone $baseQuery)->where('overtime_status', 'rejected')->count();

        $totalMinutes = (int) (clone $baseQuery)->where('overtime_status', 'approved')->sum('overtime_minutes');
        $totalHours = round($totalMinutes / 60, 1);

        return response()->json([
            'success' => true,
            'data' => [
                'pending' => $pending,
                'approved' => $approved,
                'rejected' => $rejected,
                'total_minutes' => $totalMinutes,
                'total_hours' => $totalHours,
            ],
        ]);
    }

    /**
     * PUT /api/attendance/{id}/overtime/approve
     *
     * Admin menyetujui lembur karyawan.
     */
    public function approveOvertime(Request $request, int $id)
    {
        $record = Attendance::findOrFail($id);

        if (! $record->is_overtime) {
            return response()->json([
                'success' => false,
                'message' => 'Rekaman ini tidak terdeteksi lembur.',
            ], 422);
        }

        if ($record->overtime_status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Status lembur rekaman ini sudah diputuskan sebelumnya.',
            ], 422);
        }

        $record->update([
            'overtime_status' => 'approved',
            'overtime_reviewed_by' => $request->user()->id,
            'overtime_reviewed_at' => now(),
            'overtime_admin_note' => $request->input('overtime_admin_note'),
            'status_approval_lembur' => 'disetujui', // sync backward compatibility
        ]);

        // Kirim notifikasi ke karyawan
        Notification::create([
            'user_id' => $record->employee->user_id,
            'title' => 'Lembur Disetujui ✅',
            'body' => 'Lembur Anda tanggal '.($record->date ? $record->date->toDateString() : '-').' telah disetujui.',
            'type' => 'overtime',
            'data' => ['attendance_id' => $record->id],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Lembur disetujui.',
            'data' => new AttendanceResource($record->fresh(['employee.user', 'employee.department'])),
        ]);
    }

    /**
     * PUT /api/attendance/{id}/overtime/reject
     *
     * Admin menolak lembur karyawan. Catatan alasan wajib diisi.
     */
    public function rejectOvertime(Request $request, int $id)
    {
        $request->validate([
            'overtime_admin_note' => 'required|string|min:1|max:255',
        ], [
            'overtime_admin_note.required' => 'Alasan penolakan wajib diisi.',
        ]);

        $record = Attendance::findOrFail($id);

        if (! $record->is_overtime) {
            return response()->json([
                'success' => false,
                'message' => 'Rekaman ini tidak terdeteksi lembur.',
            ], 422);
        }

        if ($record->overtime_status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Status lembur rekaman ini sudah diputuskan sebelumnya.',
            ], 422);
        }

        $record->update([
            'overtime_status' => 'rejected',
            'overtime_reviewed_by' => $request->user()->id,
            'overtime_reviewed_at' => now(),
            'overtime_admin_note' => $request->input('overtime_admin_note'),
            'status_approval_lembur' => 'ditolak', // sync backward compatibility
        ]);

        // Kirim notifikasi ke karyawan
        Notification::create([
            'user_id' => $record->employee->user_id,
            'title' => 'Lembur Ditolak ❌',
            'body' => 'Lembur Anda tanggal '.($record->date ? $record->date->toDateString() : '-').' ditolak. Alasan: '.$request->input('overtime_admin_note'),
            'type' => 'overtime',
            'data' => ['attendance_id' => $record->id],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Lembur ditolak.',
            'data' => new AttendanceResource($record->fresh(['employee.user', 'employee.department'])),
        ]);
    }

    /**
     * GET /api/attendance/location-name?lat=...&lng=...
     *
     * Mengonversi koordinat GPS menjadi nama wilayah (reverse geocoding) via OpenStreetMap Nominatim
     * dengan cache 30 hari per grid ~11 meter agar cepat dan tidak membebani API eksternal.
     */
    public function reverseGeocode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
        ]);

        $lat = (float) $validated['lat'];
        $lng = (float) $validated['lng'];
        $cacheKey = sprintf('attendance:reverse_geo:%.4f:%.4f', $lat, $lng);

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ! empty($cached['area_name'])) {
            return response()->json([
                'success' => true,
                'data' => $cached,
            ]);
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'SistemAbsensiRSUCL/1.0 (+https://www.absensirsucl.com)',
                'Accept' => 'application/json',
            ])->timeout(5)->get('https://nominatim.openstreetmap.org/reverse', [
                'format' => 'jsonv2',
                'lat' => $lat,
                'lon' => $lng,
                'zoom' => 18,
                'addressdetails' => 1,
                'accept-language' => 'id',
            ]);

            if (! $response->successful()) {
                return response()->json(['success' => true, 'data' => null]);
            }

            $formatted = $this->formatNominatimLocation((array) $response->json());
            if ($formatted === null) {
                return response()->json(['success' => true, 'data' => null]);
            }

            Cache::put($cacheKey, $formatted, now()->addDays(30));

            return response()->json([
                'success' => true,
                'data' => $formatted,
            ]);
        } catch (\Throwable) {
            return response()->json(['success' => true, 'data' => null]);
        }
    }

    /**
     * Merangkum struktur alamat OpenStreetMap Nominatim menjadi nama wilayah yang ringkas.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, ?string>|null
     */
    private function formatNominatimLocation(array $payload): ?array
    {
        $addr = is_array($payload['address'] ?? null) ? $payload['address'] : [];

        $road = $this->firstNonEmptyString($addr, ['road', 'pedestrian', 'footway', 'amenity', 'building']);
        $village = $this->firstNonEmptyString($addr, ['village', 'suburb', 'neighbourhood', 'quarter']);
        $district = $this->firstNonEmptyString($addr, ['subdistrict', 'city_district', 'district', 'municipality']);
        $city = $this->firstNonEmptyString($addr, ['city', 'town', 'regency', 'county', 'state_district']);

        $parts = array_values(array_unique(array_filter([$road, $village, $district, $city])));
        $fullAddress = is_string($payload['display_name'] ?? null) ? trim($payload['display_name']) : null;
        $areaName = $parts !== [] ? implode(', ', $parts) : ($fullAddress ?: null);

        if ($areaName === null || $areaName === '') {
            return null;
        }

        return [
            'area_name' => $areaName,
            'full_address' => $fullAddress ?: $areaName,
            'road' => $road,
            'village' => $village,
            'district' => $district,
            'city' => $city,
        ];
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<int, string>  $keys
     */
    private function firstNonEmptyString(array $source, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $source[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}

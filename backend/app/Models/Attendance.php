<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

use App\Models\Employee;
use App\Models\LeaveRequest;
use Carbon\Carbon;

/**
 * Model Attendance
 * 
 * Merepresentasikan data kehadiran/absensi karyawan.
 * Menyimpan informasi waktu check-in, check-out, status kehadiran (hadir, terlambat, dll),
 * serta data koordinat geolokasi untuk validasi geofencing.
 */
class Attendance extends Model
{
    use SoftDeletes;

    // Nama tabel di database
    protected $table = 'attendance';

    // Kolom-kolom yang dapat diisi secara massal (mass assignment)
    protected $fillable = [
        'employee_id', 'schedule_id', 'is_emergency_callout', 'date', 'check_in', 'check_out',
        'status', 'latitude', 'longitude', 'accuracy',
        'is_within_geofence', 'note',
        'checkin_location_note', 'checkout_location_note',
        'image_check_in', 'image_check_out',
        // Pulang Cepat (Early Checkout)
        'is_early_checkout', 'early_checkout_reason',
        'early_checkout_status', 'early_checkout_admin_note',
        // Lembur (Overtime)
        'is_overtime', 'overtime_minutes', 'overtime_note',
        'overtime_status', 'overtime_reviewed_by', 'overtime_reviewed_at', 'overtime_admin_note',
        // New Overtime System
        'jam_pulang_normal', 'is_lembur', 'durasi_lembur_menit', 'keterangan_lembur', 'status_approval_lembur',
        // Foto, Koordinat, dan Jarak Detail
        'checkin_photo_url', 'checkout_photo_url',
        'checkin_latitude', 'checkin_longitude', 'checkout_latitude', 'checkout_longitude',
        'checkin_distance_meters', 'checkout_distance_meters',
        // Holiday Work
        'is_holiday_work', 'holiday_id',
        // Dinas Luar (Surat Tugas)
        'is_dinas_luar', 'assignment_letter_id',
    ];

    // Konversi tipe data otomatis oleh Eloquent
    protected $casts = [
        'date'                  => 'date',
        'is_emergency_callout'  => 'boolean',
        'is_within_geofence'    => 'boolean',
        'accuracy'            => 'float',
        'is_early_checkout'   => 'boolean',
        'is_overtime'         => 'boolean',
        'overtime_minutes'    => 'integer',
        'is_lembur'           => 'boolean',
        'durasi_lembur_menit' => 'integer',
        'checkin_latitude'    => 'float',
        'checkin_longitude'   => 'float',
        'checkout_latitude'   => 'float',
        'checkout_longitude'  => 'float',
        'checkin_distance_meters'  => 'integer',
        'checkout_distance_meters' => 'integer',
        'is_holiday_work'     => 'boolean',
        'is_dinas_luar'       => 'boolean',
        'overtime_reviewed_at' => 'datetime',
    ];

    /**
     * Relasi ke model Employee.
     * Setiap data absensi dimiliki oleh satu karyawan.
     */
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Relasi ke model Schedule.
     */
    public function schedule()
    {
        return $this->belongsTo(Schedule::class, 'schedule_id');
    }

    /**
     * Relasi ke model Holiday.
     */
    public function holiday()
    {
        return $this->belongsTo(Holiday::class);
    }

    /**
     * Relasi ke model AssignmentLetter (Surat Tugas yang aktif saat absensi ini dilakukan).
     */
    public function assignmentLetter()
    {
        return $this->belongsTo(AssignmentLetter::class);
    }

    /**
     * Relasi ke model User (Admin yang menyetujui/menolak lembur).
     */
    public function overtimeReviewedBy()
    {
        return $this->belongsTo(User::class, 'overtime_reviewed_by');
    }

    /**
     * Accessor untuk menghitung durasi kerja karyawan dalam menit.
     * Dihitung berdasarkan selisih waktu check-in dan check-out.
     * 
     * @return int|null Durasi dalam menit, atau null jika belum check-out/belum check-in
     */
    public function getDurationMinutesAttribute(): ?int
    {
        $checkInTime = $this->effective_checkin_time ?: $this->check_in;
        if (!$checkInTime || !$this->check_out) return null;
        $in  = strtotime($checkInTime);
        $out = strtotime($this->check_out);
        if ($in === false || $out === false) return null;
        if ($out < $in) {
            $out += 86400; // Shift malam/lintas hari
        }
        return (int) round(($out - $in) / 60);
    }

    /**
     * Menghasilkan data laporan bulanan secara real-time untuk bulan dan tahun tertentu.
     * Metode ini mengkalkulasi ketidakhadiran (Alpa), cuti/izin, dan kehadiran reguler
     * berdasarkan jadwal shift yang dimiliki karyawan.
     *
     * @param int $month Bulan laporan (1-12)
     * @param int $year Tahun laporan (misal: 2026)
     * @param int|null $employeeId ID Karyawan tertentu jika ingin memfilter data per karyawan
     * @param bool $compact Mode ringkas hemat memori untuk agregasi rekap bulanan
     * @return array Daftar record laporan kehadiran karyawan
     */
    public static function getMonthlyReportData(int $month, int $year, ?int $employeeId = null, bool $compact = false): array
    {
        $month = max(1, min(12, $month));
        $year = max(2020, min(2100, $year));

        // 1. Tentukan tanggal awal dan akhir bulan yang dilaporkan
        $startDate = Carbon::createFromDate($year, $month, 1, 'Asia/Jakarta')->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        // 2. Ambil data karyawan yang aktif beserta relasinya (termasuk children shift untuk resolusi tanpa N+1)
        $employeeRelations = $compact
            ? ['user', 'department', 'schedules.children']
            : ['user', 'department', 'position', 'schedules.children'];
        $employeesQuery = Employee::with($employeeRelations)
            ->where('status', 'active');
        if ($employeeId) {
            $employeesQuery->where('id', $employeeId);
        }
        $employees = $employeesQuery->get();

        // Pre-load master shift beserta sub-shift anak sekali saja agar resolusi di dalam loop bebas query
        $schedulesById = Schedule::with('children')->get()->keyBy('id');

        // 3. Ambil data kehadiran aktual di bulan tersebut
        $attendancesQuery = self::with(['schedule'])
            ->whereYear('date', $year)
            ->whereMonth('date', $month);
        if ($employeeId) {
            $attendancesQuery->where('employee_id', $employeeId);
        }
        // Kelompokkan data kehadiran berdasarkan format: {employee_id}_{date_string} untuk lookup cepat
        $attendances = $attendancesQuery->get()->groupBy(
            fn($att) => $att->employee_id . '_' . ($att->date ? $att->date->toDateString() : '')
        );

        // 4. Ambil data pengajuan cuti/izin yang disetujui (status: approved) pada rentang bulan tersebut
        $leaveRequestsQuery = LeaveRequest::where('status', 'approved')
            ->whereDate('start_date', '<=', $endDate->toDateString())
            ->where(function($q) use ($startDate) {
                $q->where(function($q2) use ($startDate) {
                    $q2->whereNull('actual_end_date')
                       ->whereDate('end_date', '>=', $startDate->toDateString());
                })->orWhere(function($q2) use ($startDate) {
                    $q2->whereNotNull('actual_end_date')
                       ->whereDate('actual_end_date', '>=', $startDate->toDateString());
                });
            });
        if ($employeeId) {
            $leaveRequestsQuery->where('employee_id', $employeeId);
        }
        $leaveRequests = $leaveRequestsQuery->get()->groupBy('employee_id');

        // Map nama hari lokal untuk mencocokkan jadwal shift
        $dayMap = [
            0 => 'Minggu', 1 => 'Senin', 2 => 'Selasa',
            3 => 'Rabu',   4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu',
        ];

        // Batasi pengecekan Alpa hingga hari ini (jika memeriksa bulan berjalan, agar hari esok tidak dianggap Alpa)
        $nowRef = Carbon::now('Asia/Jakarta');
        $today = $nowRef->copy()->startOfDay();
        $limitDate = $endDate->gt($today) ? $today : $endDate;

        // Cari tanggal absensi pertama di sistem untuk menghindari pembuatan record Alpa sebelum sistem diimplementasikan
        $firstAttendanceDate = null;
        try {
            $firstAttendanceDate = self::min('date');
        } catch (\Throwable) {
            $firstAttendanceDate = null;
        }
        try {
            $systemStartDate = $firstAttendanceDate
                ? Carbon::parse($firstAttendanceDate, 'Asia/Jakarta')->startOfDay()
                : $today;
        } catch (\Throwable) {
            $systemStartDate = $today;
        }

        // Pre-fetch semua roster tanggal spesifik (work_date) untuk bulan ini
        $dateRosters = collect();
        try {
            if (\Illuminate\Support\Facades\Schema::hasColumn('employee_schedule', 'work_date')) {
                $dateRosters = \Illuminate\Support\Facades\DB::table('employee_schedule')
                    ->join('schedules', 'employee_schedule.schedule_id', '=', 'schedules.id')
                    ->whereYear('employee_schedule.work_date', $year)
                    ->whereMonth('employee_schedule.work_date', $month)
                    ->whereNotNull('employee_schedule.work_date')
                    ->when($employeeId, fn($q) => $q->where('employee_schedule.employee_id', $employeeId))
                    ->select(
                        'employee_schedule.employee_id',
                        'employee_schedule.work_date',
                        'schedules.name',
                        'schedules.shift_type',
                        'schedules.start_time',
                        'schedules.end_time',
                        'schedules.checkin_window_end_time',
                        'schedules.parent_id',
                        'schedules.id as schedule_id'
                    )
                    ->get()
                    ->groupBy(fn($r) => $r->employee_id . '_' . substr((string) $r->work_date, 0, 10));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('dateRosters fetch notice: ' . $e->getMessage());
            $dateRosters = collect();
        }

        // Pre-fetch seluruh hari libur dan penugasan libur bulan ini (menghindari ribuan query di dalam loop)
        $holidaysByDate = \App\Models\Holiday::whereYear('date', $year)
            ->whereMonth('date', $month)
            ->get()
            ->keyBy(fn($h) => $h->date instanceof Carbon ? $h->date->toDateString() : substr((string) $h->date, 0, 10));
        $holidayIds = $holidaysByDate->pluck('id')->all();
        $holidayAssignedSet = !empty($holidayIds)
            ? \App\Models\HolidayWorkAssignment::whereIn('holiday_id', $holidayIds)
                ->get()
                ->mapWithKeys(fn($a) => [$a->holiday_id . '_' . $a->employee_id => true])
            : collect();

        $reportRecords = [];

        $fmtUrl = function(?string $path): ?string {
            if (empty($path)) return null;
            if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, 'data:')) return $path;
            return url($path);
        };

        $resolveEffectiveShift = function(self $attRecord, ?object $matchingShift, Carbon $date, Employee $emp) use ($schedulesById): object {
            if (
                $attRecord->relationLoaded('schedule')
                && $attRecord->schedule
                && (!empty($attRecord->schedule->end_time) || !empty($attRecord->schedule->start_time))
            ) {
                return $attRecord->schedule;
            }

            $schedId = $attRecord->schedule_id ?? ($matchingShift->schedule_id ?? ($matchingShift->id ?? null));
            $schedModel = $schedId ? $schedulesById->get($schedId) : null;

            if ($schedModel && $schedModel->parent_id === null && $schedModel->children->isNotEmpty()) {
                $children = \App\Support\AttendanceRules::selectChildrenForDate(
                    $schedModel->children,
                    $date,
                    $emp,
                    (string) ($schedModel->name ?? '')
                );

                if (count($children) === 1) {
                    return $children[0];
                }

                if (count($children) > 1) {
                    $checkInStr = $attRecord->check_in ? \App\Support\AttendanceRules::normalizeTimeString($attRecord->check_in, '') : '';
                    if ($checkInStr !== '') {
                        $inMins = (int) substr($checkInStr, 0, 2) * 60 + (int) substr($checkInStr, 3, 2);
                        $bestChild = $children[0];
                        $bestDiff = 99999;
                        foreach ($children as $child) {
                            $childStart = \App\Support\AttendanceRules::normalizeTimeString($child->start_time, '08:00:00');
                            $startMins = (int) substr($childStart, 0, 2) * 60 + (int) substr($childStart, 3, 2);
                            $rawDiff = abs($inMins - $startMins);
                            $diff = min($rawDiff, 1440 - $rawDiff);
                            if ($diff < $bestDiff) {
                                $bestDiff = $diff;
                                $bestChild = $child;
                            }
                        }
                        return $bestChild;
                    }

                    return $children[0];
                }
            }

            if ($matchingShift && (!empty($matchingShift->end_time) || !empty($matchingShift->start_time))) {
                return $matchingShift;
            }

            if ($schedModel && (!empty($schedModel->end_time) || !empty($schedModel->start_time))) {
                return $schedModel;
            }

            return (object) ['start_time' => '08:30:00', 'end_time' => '17:00:00'];
        };

        // 5. Lakukan looping untuk setiap hari kalender dalam bulan tersebut
        for ($date = $startDate->copy(); $date->lte($endDate); $date->addDay()) {
            $dateStr = $date->toDateString();
            $dayOfWeekName = $dayMap[$date->dayOfWeek];
            $holiday = $holidaysByDate->get($dateStr);

            foreach ($employees as $emp) {
                $keyDate = $emp->id . '_' . $dateStr;
                $hasShift = false;
                $matchingShift = null;
                $matchingShiftName = null;
                $matchingShiftType = 'normal';

                // Prioritas 1: Cek Roster Tanggal Spesifik (work_date)
                if (isset($dateRosters[$keyDate]) && $dateRosters[$keyDate]->isNotEmpty()) {
                    $roster = $dateRosters[$keyDate]->first();
                    $hasShift = true;
                    $matchingShift = $roster;
                    $matchingShiftName = $roster->name;
                    $matchingShiftType = $roster->shift_type ?? 'normal';
                } else {
                    // Prioritas 2: Fallback ke Jadwal Mingguan
                    $matchingShift = $emp->schedules->first(function($schedule) use ($dayOfWeekName) {
                        return isset($schedule->pivot) && $schedule->pivot->day_of_week === $dayOfWeekName;
                    });
                    if ($matchingShift) {
                        $hasShift = true;
                        $matchingShiftName = $matchingShift->name;
                        $matchingShiftType = $matchingShift->shift_type ?? 'normal';
                    }
                }

                $isOffShift = false;
                if ($matchingShiftName) {
                    $uName = strtoupper($matchingShiftName);
                    if (str_contains($uName, 'LIBUR') || str_contains($uName, 'LJ') || str_contains($uName, 'OFF')) {
                        $isOffShift = true;
                    }
                }

                // Jika tidak ada shift (hari libur/off/Libur Jaga), lewati pengecekan Alpa
                if (!$hasShift || $isOffShift) {
                    continue;
                }

                $shiftName = $matchingShiftName ?? 'Reguler';

                $key = $emp->id . '_' . $dateStr;

                // Kasus A: Karyawan melakukan absensi (Check-in/Check-out ada)
                if (isset($attendances[$key])) {
                    foreach ($attendances[$key] as $attRecord) {
                        $checkOut = $attRecord->check_out;
                        $durationMin = $attRecord->duration_minutes;
                        if ($attRecord->overtime_status === 'rejected' && $attRecord->jam_pulang_normal) {
                            $checkOut = $attRecord->jam_pulang_normal;
                            if ($attRecord->check_in) {
                                $inSec = strtotime($attRecord->check_in);
                                $outSec = strtotime($attRecord->jam_pulang_normal);
                                if ($inSec !== false && $outSec !== false) {
                                    if ($outSec < $inSec) {
                                        $outSec += 86400; // overnight shift
                                    }
                                    $durationMin = (int) round(($outSec - $inSec) / 60);
                                    if ($durationMin < 0) $durationMin = 0;
                                }
                            }
                        }

                        $isIncomplete = false;
                        if ($attRecord->check_in !== null && $attRecord->check_out === null) {
                            $effectiveShift = $resolveEffectiveShift($attRecord, $matchingShift, $date, $emp);
                            $isIncomplete = \App\Support\AttendanceRules::isAttendanceIncomplete(
                                $attRecord,
                                $emp,
                                $nowRef,
                                $effectiveShift
                            );
                        }
                        $displayStatus = $isIncomplete ? 'tidak_lengkap' : $attRecord->status;

                        // Jika absensi tidak lengkap, sembunyikan checkout dan durasi
                        if ($isIncomplete) {
                            $checkOut    = null;
                            $durationMin = null;
                        }

                        if ($compact) {
                            $reportRecords[] = [
                                'employee_id' => $emp->id,
                                'date' => $dateStr,
                                'status' => $attRecord->status,
                                'duration_min' => $durationMin,
                                'overtime_minutes' => $attRecord->overtime_minutes,
                                'is_early_checkout' => (bool)$attRecord->is_early_checkout,
                                'is_holiday_work' => (bool)$attRecord->is_holiday_work,
                            ];
                            continue;
                        }

                        $reportRecords[] = [
                            'id' => $attRecord->id,
                            'employee_id' => $emp->id,
                            'date' => $dateStr,
                            'check_in' => $attRecord->check_in,
                            'check_out' => $checkOut,
                            'status' => $attRecord->status,
                            'display_status' => $displayStatus,
                            'checkin_punctuality' => $attRecord->checkin_punctuality,
                            'effective_checkin_time' => $attRecord->effective_checkin_time,
                            'duration_min' => $durationMin,
                            'latitude' => $attRecord->latitude,
                            'longitude' => $attRecord->longitude,
                            'accuracy' => $attRecord->accuracy,
                            'is_within_geofence' => (bool)$attRecord->is_within_geofence,
                            'note' => $attRecord->note,
                            'checkin_location_note' => $attRecord->checkin_location_note,
                            'checkout_location_note' => $attRecord->checkout_location_note,
                            'employee' => [
                                'id' => $emp->id,
                                'name' => $emp->user?->name ?? 'Karyawan',
                                'nik_ktp' => $emp->nik_ktp,
                                'department' => $emp->department?->name ?? 'Umum',
                                'position' => $emp->position?->name ?? 'Staff',
                                'profile_picture' => $fmtUrl($emp->user?->profile_picture),
                            ],
                            'image_check_in' => $fmtUrl($attRecord->image_check_in),
                            'image_check_out' => $fmtUrl($attRecord->image_check_out),
                            'checkin_photo_url' => $fmtUrl($attRecord->checkin_photo_url ?? $attRecord->image_check_in),
                            'checkout_photo_url' => $fmtUrl($attRecord->checkout_photo_url ?? $attRecord->image_check_out),
                            'checkin_latitude' => $attRecord->checkin_latitude,
                            'checkin_longitude' => $attRecord->checkin_longitude,
                            'checkout_latitude' => $attRecord->checkout_latitude,
                            'checkout_longitude' => $attRecord->checkout_longitude,
                            'checkin_distance_meters' => $attRecord->checkin_distance_meters,
                            'checkout_distance_meters' => $attRecord->checkout_distance_meters,
                            'jam_pulang_normal' => $attRecord->jam_pulang_normal,
                            'is_lembur' => (bool)$attRecord->is_lembur,
                            'durasi_lembur_menit' => $attRecord->durasi_lembur_menit,
                            'keterangan_lembur' => $attRecord->keterangan_lembur,
                            'status_approval_lembur' => $attRecord->status_approval_lembur,
                            'is_early_checkout' => (bool)$attRecord->is_early_checkout,
                            'is_overtime' => (bool)$attRecord->is_overtime,
                            'overtime_minutes' => $attRecord->overtime_minutes,
                            'overtime_status' => $attRecord->overtime_status,
                            'is_holiday_work' => (bool)$attRecord->is_holiday_work,
                            'shift_name' => $attRecord->schedule ? $attRecord->schedule->name : $shiftName,
                            'shift_type' => $matchingShiftType ?? 'normal',
                        ];
                    }
                } else {
                    // Kasus B: Karyawan tidak absen. Periksa apakah sedang cuti/izin/sakit
                    $empLeaves = $leaveRequests->get($emp->id, collect());
                    $matchingLeave = $empLeaves->first(function($leave) use ($dateStr) {
                        $startDateStr = $leave->start_date instanceof \Carbon\Carbon ? $leave->start_date->toDateString() : (string) $leave->start_date;
                        $endDateStr = $leave->effective_end_date instanceof \Carbon\Carbon ? $leave->effective_end_date->toDateString() : (string) $leave->effective_end_date;
                        return $startDateStr && $endDateStr && $dateStr >= $startDateStr && $dateStr <= $endDateStr;
                    });

                    if ($matchingLeave) {
                        if ($compact) {
                            $reportRecords[] = [
                                'employee_id' => $emp->id,
                                'date' => $dateStr,
                                'status' => $matchingLeave->type,
                                'duration_min' => null,
                                'overtime_minutes' => 0,
                                'is_early_checkout' => false,
                                'is_holiday_work' => false,
                            ];
                            continue;
                        }

                        $reportRecords[] = [
                            'id' => null,
                            'employee_id' => $emp->id,
                            'date' => $dateStr,
                            'check_in' => null,
                            'check_out' => null,
                            'status' => $matchingLeave->type, // cuti, izin, sakit
                            'duration_min' => null,
                            'latitude' => null,
                            'longitude' => null,
                            'accuracy' => null,
                            'is_within_geofence' => false,
                            'note' => $matchingLeave->reason,
                            'employee' => [
                                'id' => $emp->id,
                                'name' => $emp->user?->name ?? 'Karyawan',
                                'nik_ktp' => $emp->nik_ktp,
                                'department' => $emp->department?->name ?? 'Umum',
                                'position' => $emp->position?->name ?? 'Staff',
                                'profile_picture' => $fmtUrl($emp->user?->profile_picture),
                            ],
                            'image_check_in' => null,
                            'image_check_out' => null,
                            
                            // New fields
                            'checkin_photo_url'        => null,
                            'checkout_photo_url'       => null,
                            'checkin_latitude'         => null,
                            'checkin_longitude'        => null,
                            'checkout_latitude'        => null,
                            'checkout_longitude'       => null,
                            'checkin_distance_meters'  => null,
                            'checkout_distance_meters' => null,
                            'is_early_checkout'        => false,
                            'is_holiday_work'          => false,

                            'shift_name' => $shiftName,
                            'shift_type' => $matchingShiftType ?? 'normal',
                        ];
                    } else {
                        // Kasus C: Tidak ada absensi dan tidak ada izin.
                        // Karyawan dinyatakan Alpa jika tanggal tersebut adalah hari lalu/hari ini,
                        // dan setelah sistem absensi resmi dimulai.
                        if ($date->lte($limitDate) && $date->gte($systemStartDate)) {
                            // Cek jika hari libur nasional (sudah di-prefetch sebelum loop)
                            if ($holiday) {
                                // Cek jika tidak ditugaskan kerja pada hari libur ini
                                if (!$holidayAssignedSet->has($holiday->id . '_' . $emp->id)) {
                                    continue; // Lewati, jangan catat sebagai alpa
                                }
                            }

                            $status = 'alpha';
                            $note = 'Tidak Hadir Tanpa Keterangan';

                            if ($date->isToday()) {
                                $status = 'belum_hadir';
                                $note = 'Belum Absen Masuk';
                            }

                            if ($compact) {
                                $reportRecords[] = [
                                    'employee_id' => $emp->id,
                                    'date' => $dateStr,
                                    'status' => $status,
                                    'duration_min' => null,
                                    'overtime_minutes' => 0,
                                    'is_early_checkout' => false,
                                    'is_holiday_work' => false,
                                ];
                                continue;
                            }

                            $reportRecords[] = [
                                'id' => null,
                                'employee_id' => $emp->id,
                                'date' => $dateStr,
                                'check_in' => null,
                                'check_out' => null,
                                'status' => $status,
                                'duration_min' => null,
                                'latitude' => null,
                                'longitude' => null,
                                'accuracy' => null,
                                'is_within_geofence' => false,
                                'note' => $note,
                                'employee' => [
                                    'id' => $emp->id,
                                    'name' => $emp->user?->name ?? 'Karyawan',
                                    'nik_ktp' => $emp->nik_ktp,
                                    'department' => $emp->department?->name ?? 'Umum',
                                    'position' => $emp->position?->name ?? 'Staff',
                                    'profile_picture' => $fmtUrl($emp->user?->profile_picture),
                                ],
                                'image_check_in' => null,
                                'image_check_out' => null,
                                
                                // New fields
                                'checkin_photo_url'        => null,
                                'checkout_photo_url'       => null,
                                'checkin_latitude'         => null,
                                'checkin_longitude'        => null,
                                'checkout_latitude'        => null,
                                'checkout_longitude'       => null,
                                'checkin_distance_meters'  => null,
                                'checkout_distance_meters' => null,
                                'is_early_checkout'        => false,
                                'is_holiday_work'          => false,

                                'shift_name' => $shiftName,
                                'shift_type' => $matchingShiftType ?? 'normal',
                            ];
                        }
                    }
                }
            }
        }

        if (!$compact) {
            // 6. Urutkan laporan berdasarkan tanggal terbaru (desc), lalu nama departemen (asc), lalu nama karyawan (asc)
            usort($reportRecords, function($a, $b) {
                $dateComp = strcmp($b['date'], $a['date']);
                if ($dateComp !== 0) return $dateComp;

                $deptComp = strcmp($a['employee']['department'], $b['employee']['department']);
                if ($deptComp !== 0) return $deptComp;

                return strcmp($a['employee']['name'], $b['employee']['name']);
            });
        }

        return $reportRecords;
    }
}

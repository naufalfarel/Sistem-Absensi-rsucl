<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\HolidayWorkAssignment;
use App\Models\LeaveRequest;
use App\Models\Schedule;
use App\Models\Setting;
use App\Support\AttendanceRules;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AbsenceReconciliationService
{
    private const DAY_NAMES = [
        0 => 'Minggu',
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
    ];

    private const DAY_NAMES_EN = [
        0 => 'Sunday',
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
    ];

    public function reconcileOutstanding(?CarbonInterface $now = null): int
    {
        $now = $now ? Carbon::instance($now) : Carbon::now('Asia/Jakarta');
        $endDate = $now->copy()->subDay()->startOfDay();
        $lastReconciled = Setting::get('alpha_reconciled_through');

        if ($lastReconciled) {
            $startDate = Carbon::parse($lastReconciled, 'Asia/Jakarta')->addDay()->startOfDay();
        } else {
            $firstAttendanceDate = Attendance::withTrashed()->orderBy('date')->value('date');
            if (! $firstAttendanceDate) {
                return 0;
            }
            $startDate = Carbon::parse($firstAttendanceDate, 'Asia/Jakarta')->startOfDay();
        }

        if ($startDate->gt($endDate)) {
            return 0;
        }

        $created = 0;
        for ($date = $startDate->copy(); $date->lte($endDate); $date->addDay()) {
            $created += $this->reconcileDate($date, $now);
            Setting::set('alpha_reconciled_through', $date->toDateString());
        }

        return $created;
    }

    public function reconcileDate(string|CarbonInterface $date, ?CarbonInterface $now = null): int
    {
        $date = ($date instanceof CarbonInterface ? Carbon::instance($date) : Carbon::parse($date, 'Asia/Jakarta'))->startOfDay();
        $now = $now ? Carbon::instance($now) : Carbon::now('Asia/Jakarta');

        if ($date->gt($now->copy()->startOfDay())) {
            return 0;
        }

        $employees = Employee::query()
            ->with(['user', 'department'])
            ->where('status', 'active')
            ->where(function ($query) use ($date) {
                $query->whereNull('join_date')->orWhereDate('join_date', '<=', $date->toDateString());
            })
            ->get(['id', 'user_id', 'department_id', 'join_date']);

        if ($employees->isEmpty()) {
            return 0;
        }

        $employeeIds = $employees->pluck('id');
        $dateString = $date->toDateString();
        $existingEmployeeIds = Attendance::withTrashed()
            ->whereDate('date', $dateString)
            ->whereIn('employee_id', $employeeIds)
            ->pluck('employee_id')
            ->flip();
        $leaveEmployeeIds = $this->approvedLeaveEmployeeIds($employeeIds, $dateString);
        $dateSchedules = $this->dateSchedules($employeeIds, $dateString);
        $weeklySchedules = $this->weeklySchedules($employeeIds, $date->dayOfWeek);
        $schedulesById = Schedule::with('children')->get()->keyBy('id');
        $approvedParents = $schedulesById->filter(function (Schedule $sched): bool {
            return $sched->parent_id === null
                && ($sched->status === 'approved' || $sched->status === null);
        })->values();
        $holiday = Holiday::whereDate('date', $dateString)->first();
        $holidayAssignments = $holiday
            ? HolidayWorkAssignment::where('holiday_id', $holiday->id)->pluck('employee_id')->flip()
            : collect();

        $timestamp = now();
        $rows = [];

        foreach ($employees as $employee) {
            if ($existingEmployeeIds->has($employee->id) || $leaveEmployeeIds->has($employee->id)) {
                continue;
            }

            $schedule = $this->resolveWorkingScheduleForEmployee(
                $employee,
                $date,
                $dateSchedules,
                $weeklySchedules,
                $schedulesById,
                $approvedParents
            );

            if (! $schedule) {
                continue;
            }

            if ($holiday && ! $holidayAssignments->has($employee->id)) {
                continue;
            }

            if ($date->isToday() && ! $this->isCheckinWindowClosed($date, $schedule, $now)) {
                continue;
            }

            $rows[] = [
                'employee_id' => $employee->id,
                'schedule_id' => $schedule->id,
                'date' => $dateString,
                'status' => 'alpha',
                'note' => 'Tidak Hadir Tanpa Keterangan'.($holiday ? ' (Mangkir Penugasan)' : ''),
                'is_holiday_work' => false,
                'holiday_id' => $holiday?->id,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        return $rows === [] ? 0 : DB::table('attendance')->insertOrIgnore($rows);
    }

    public function isCheckinWindowClosed(CarbonInterface $date, object $schedule, ?CarbonInterface $now = null): bool
    {
        $now = $now ? Carbon::instance($now) : Carbon::now('Asia/Jakarta');
        $startTime = AttendanceRules::normalizeTimeString($schedule->start_time ?? null, '08:30:00');
        $endTime = AttendanceRules::normalizeTimeString($schedule->end_time ?? null, '17:00:00');
        $shiftStart = Carbon::parse($date->toDateString().' '.$startTime, 'Asia/Jakarta');

        $rawWindowEnd = ! empty($schedule->checkin_window_end_time)
            ? AttendanceRules::normalizeTimeString((string) $schedule->checkin_window_end_time, '')
            : '';

        if ($rawWindowEnd !== '') {
            $windowEnd = Carbon::parse($date->toDateString().' '.$rawWindowEnd, 'Asia/Jakarta');
            if ($windowEnd->lte($shiftStart)) {
                $windowEnd->addDay();
            }
        } else {
            $shiftEnd = Carbon::parse($date->toDateString().' '.$endTime, 'Asia/Jakarta');
            if ($shiftEnd->lte($shiftStart)) {
                $shiftEnd->addDay();
            }
            $windowEnd = $shiftStart->copy()->addMinutes((int) ($shiftStart->diffInMinutes($shiftEnd) / 2));
        }

        return $now->gt($windowEnd);
    }

    /**
     * Menyamakan resolusi jadwal kerja harian dengan AttendanceRules::resolveAllShiftsFor()
     * (Prioritas 1: roster work_date -> Prioritas 2: mingguan day_of_week -> Prioritas 3: departemen/kantor reguler),
     * menggunakan data yang sudah di-preload agar bebas N+1 query.
     */
    private function resolveWorkingScheduleForEmployee(
        Employee $employee,
        Carbon $date,
        Collection $dateSchedules,
        Collection $weeklySchedules,
        Collection $schedulesById,
        Collection $approvedParents
    ): ?Schedule {
        $expand = function (?Schedule $sched) use ($date, $employee): array {
            if (! $sched) {
                return [];
            }

            if ($sched->parent_id === null && $sched->relationLoaded('children') && $sched->children->isNotEmpty()) {
                return AttendanceRules::selectChildrenForDate(
                    $sched->children,
                    $date,
                    $employee,
                    (string) ($sched->name ?? '')
                );
            }

            return [$sched];
        };

        // Prioritas 1: Roster tanggal spesifik (work_date) — baris eksplisit libur/OFF menghentikan fallback
        if ($dateSchedules->has($employee->id)) {
            $expanded = collect();
            foreach ($dateSchedules->get($employee->id) as $row) {
                if (empty($row->schedule_id)) {
                    continue;
                }
                $sched = $schedulesById->get($row->schedule_id);
                if (! $sched || $this->isOffScheduleName($sched->name)) {
                    continue;
                }
                foreach ($expand($sched) as $leaf) {
                    $expanded->push($leaf);
                }
            }

            return $this->workingSchedule($expanded);
        }

        // Prioritas 2: Jadwal mingguan (day_of_week, termasuk bahasa Inggris & ekspansi sub-shift anak)
        if ($weeklySchedules->has($employee->id)) {
            $expanded = collect();
            foreach ($weeklySchedules->get($employee->id) as $row) {
                $sched = $row->schedule_id ? $schedulesById->get($row->schedule_id) : null;
                foreach ($expand($sched) as $leaf) {
                    $expanded->push($leaf);
                }
            }

            return $this->workingSchedule($expanded);
        }

        // Prioritas 3: Fallback departemen / template kantor reguler pada selain hari Minggu
        if ($date->dayOfWeek !== 0) {
            if ($employee->department_id) {
                $deptParents = $approvedParents->filter(function (Schedule $parent) use ($employee): bool {
                    return $parent->owner_department_id === $employee->department_id
                        && ! $this->isOffScheduleName($parent->name);
                });
                if ($deptParents->isNotEmpty()) {
                    $expanded = collect();
                    foreach ($deptParents as $parent) {
                        foreach ($expand($parent) as $leaf) {
                            $expanded->push($leaf);
                        }
                    }
                    $resolved = $this->workingSchedule($expanded);
                    if ($resolved) {
                        return $resolved;
                    }
                }
            }

            $regulerParents = $approvedParents->filter(function (Schedule $parent) use ($employee): bool {
                $deptMatches = $parent->owner_department_id === null
                    || ($employee->department_id && $parent->owner_department_id === $employee->department_id);
                if (! $deptMatches) {
                    return false;
                }

                $lower = mb_strtolower((string) ($parent->name ?? ''));

                return str_contains($lower, 'office')
                    || str_contains($lower, 'kantor')
                    || str_starts_with($lower, 'reguler')
                    || str_starts_with($lower, 'administrasi');
            });

            if ($regulerParents->isNotEmpty()) {
                $expanded = collect();
                foreach ($regulerParents as $parent) {
                    foreach ($expand($parent) as $leaf) {
                        $expanded->push($leaf);
                    }
                }

                return $this->workingSchedule($expanded);
            }
        }

        return null;
    }

    private function isOffScheduleName(?string $name): bool
    {
        $upper = mb_strtoupper((string) $name);

        return $upper !== ''
            && (str_contains($upper, 'LIBUR') || str_contains($upper, 'LJ') || str_contains($upper, 'OFF'));
    }

    private function approvedLeaveEmployeeIds(Collection $employeeIds, string $date): Collection
    {
        return LeaveRequest::where('status', 'approved')
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('start_date', '<=', $date)
            ->where(function ($query) use ($date) {
                $query->where(function ($nested) use ($date) {
                    $nested->whereNull('actual_end_date')->whereDate('end_date', '>=', $date);
                })->orWhere(function ($nested) use ($date) {
                    $nested->whereNotNull('actual_end_date')->whereDate('actual_end_date', '>=', $date);
                });
            })
            ->pluck('employee_id')
            ->flip();
    }

    private function dateSchedules(Collection $employeeIds, string $date): Collection
    {
        if (! Schema::hasColumn('employee_schedule', 'work_date')) {
            return collect();
        }

        return DB::table('employee_schedule')
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', $date)
            ->whereNotNull('work_date')
            ->get(['employee_id', 'schedule_id'])
            ->groupBy('employee_id');
    }

    private function weeklySchedules(Collection $employeeIds, int $dayOfWeek): Collection
    {
        $idName = mb_strtolower(self::DAY_NAMES[$dayOfWeek]);
        $enName = mb_strtolower(self::DAY_NAMES_EN[$dayOfWeek]);

        $query = DB::table('employee_schedule')
            ->whereIn('employee_id', $employeeIds)
            ->whereRaw('LOWER(day_of_week) IN (?, ?)', [$idName, $enName]);

        if (Schema::hasColumn('employee_schedule', 'work_date')) {
            $query->whereNull('work_date');
        }

        return $query->get(['employee_id', 'schedule_id'])->groupBy('employee_id');
    }

    private function workingSchedule(Collection $schedules): ?Schedule
    {
        return $schedules->first(function (Schedule $schedule): bool {
            return ! $this->isOffScheduleName($schedule->name);
        });
    }
}

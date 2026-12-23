<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Employee;
use App\Models\Setting;
use App\Support\AttendanceRules;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class AttendanceCorrectionService
{
    public const LIMIT = 3;

    public function used(Employee $employee, Carbon $day): int
    {
        return AttendanceCorrection::where('employee_id', $employee->id)
            ->whereBetween('work_date', [$day->copy()->startOfMonth()->toDateString(), $day->copy()->endOfMonth()->toDateString()])
            ->where('status', '!=', 'rejected')->count();
    }

    public function shifts(Employee $employee, Carbon $day, bool $lock = false): array
    {
        $date = $day->toDateString();
        $record = Attendance::withTrashed()->where('employee_id', $employee->id)
            ->whereDate('date', $date)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $holiday = AttendanceRules::holidayOn($day);
        if ($employee->status !== 'active' || $day->gt(today()) || $employee->join_date?->gt($day)
            || $record?->trashed() || ($record && ! in_array($record->status, ['alpha', 'hadir', 'telat'], true))
            || ($holiday && ! AttendanceRules::isAssignedToWorkOnHoliday($employee, $holiday))
            || $employee->leaveRequests()->where('status', 'approved')->whereDate('start_date', '<=', $date)
                ->whereRaw('DATE(COALESCE(actual_end_date, end_date)) >= ?', [$date])->exists()) {
            return [];
        }

        $shifts = [];
        foreach (AttendanceRules::resolveAllShiftsFor($employee, $day) as $shift) {
            if (($record?->schedule_id && $record->schedule_id != $shift->id)
                || in_array($shift->status, ['pending', 'rejected'], true)
                || preg_match('/\b(libur|off|lj)\b/i', $shift->name)) {
                continue;
            }
            $start = AttendanceRules::normalizeTimeString($shift->start_time, '');
            $end = AttendanceRules::normalizeTimeString($shift->end_time, '');
            if (! $start || ! $end || $start === $end) {
                continue;
            }
            $from = Carbon::parse("$date $start");
            $to = Carbon::parse("$date $end");
            if ($to->lt($from)) {
                $to->addDay();
            }
            $closed = $to->copy()->addDays(3)->endOfDay();
            $shifts[] = [
                'schedule_id' => $shift->id, 'shift_name' => $shift->name,
                'shift_start' => $from->toDateTimeString(), 'shift_end' => $to->toDateTimeString(),
                'attendance_id' => $record?->id, 'original_status' => $record?->status,
                'original_in' => $record?->check_in, 'original_out' => $record?->check_out,
                'deadline' => $closed->toDateTimeString(),
                'blocked' => match (true) {
                    (bool) ($record?->check_in && $record?->check_out) => 'Absensi sudah lengkap.',
                    now()->lt($to) => 'Shift belum selesai. Ajukan setelah jam pulang.',
                    now()->gt($closed) => 'Batas pengajuan tiga hari sudah lewat.',
                    default => null,
                },
            ];
        }

        return $shifts;
    }

    public function prepare(Employee $employee, array $input): array
    {
        $day = Carbon::parse($input['work_date'])->startOfDay();
        $shift = collect($this->shifts($employee, $day, true))->firstWhere('schedule_id', $input['schedule_id']);
        $this->ensure($shift !== null, 'Tidak ada shift kerja yang sesuai pada tanggal ini.');
        $this->ensure(! $shift['blocked'], $shift['blocked'] ?? '');
        $this->ensure(! AttendanceCorrection::where('employee_id', $employee->id)
            ->where('work_date', $input['work_date'])->where('status', '!=', 'rejected')->exists(),
            'Sudah ada pengajuan untuk tanggal ini.');
        $this->ensure($this->used($employee, $day) < self::LIMIT, 'Batas tiga pengajuan bulan ini sudah tercapai.');
        unset($shift['deadline'], $shift['blocked']);
        foreach (['in', 'out'] as $key) {
            $value = $input['check_'.$key] ?? null;
            $original = $shift['original_'.$key];
            $this->ensure(! $original || ! $value, 'Jam yang sudah tercatat hanya dapat diubah oleh admin.');
            $this->ensure((bool) ($original ?: $value), 'Lengkapi jam masuk dan pulang aktual.');
            $shift['requested_'.$key] = $original ?: $value.':00';
        }
        $this->times($shift['shift_start'], $shift['shift_end'], $shift['requested_in'], $shift['requested_out']);

        return $shift;
    }

    private function times(string $start, string $end, string $in, string $out): Carbon
    {
        $from = Carbon::parse($start);
        $to = Carbon::parse($end);
        $arrival = $from->copy()->setTimeFromTimeString($in);
        $departure = $from->copy()->setTimeFromTimeString($out);
        if (! $from->isSameDay($to)) {
            if ($arrival->lt($from) && $in < $to->format('H:i:s')) {
                $arrival->addDay();
            }
            if ($departure->lte($arrival)) {
                $departure->addDay();
            }
        }
        $this->ensure($arrival->lt($departure) && $arrival->lt($to) && $departure->gt($from)
            && $arrival->diffInHours($departure) < 24, 'Jam aktual harus berurutan dan sesuai dengan shift.');
        $this->ensure(! $departure->isFuture(), 'Jam aktual tidak boleh melewati waktu sekarang.');

        return $arrival;
    }

    public function apply(AttendanceCorrection $item, Employee $employee, array $input): void
    {
        $day = Carbon::parse($item->work_date);
        $shift = collect($this->shifts($employee, $day, true))->firstWhere('schedule_id', $item->schedule_id);
        $this->ensure($shift && $shift['shift_start'] === $item->shift_start && $shift['shift_end'] === $item->shift_end
            && $shift['original_in'] === $item->original_in && $shift['original_out'] === $item->original_out
            && (($shift['attendance_id'] === $item->attendance_id && $shift['original_status'] === $item->original_status)
                || (! $item->original_status && ! $item->attendance_id && $shift['original_status'] === 'alpha')),
            'Jadwal atau absensi sudah berubah. Periksa riwayat sebelum memproses ulang.');
        $in = isset($input['check_in']) ? $input['check_in'].':00' : $item->requested_in;
        $out = isset($input['check_out']) ? $input['check_out'].':00' : $item->requested_out;
        $arrival = $this->times($item->shift_start, $item->shift_end, $in, $out);
        $record = $shift['attendance_id'] ? Attendance::findOrFail($shift['attendance_id']) : new Attendance;
        $record->employee_id = $employee->id;
        $record->date = $item->work_date;
        $record->schedule_id = $item->schedule_id;
        if (! $record->check_in || $record->check_in !== $in || $record->status === 'alpha') {
            $classification = AttendanceRules::classifyCheckin($arrival, Carbon::parse($item->shift_start),
                Carbon::parse($item->shift_end), (int) Setting::get('tepat_waktu_tolerance_minutes', '10'),
                (int) Setting::get('attendance_late_tolerance_minutes', '10'));
            $record->status = $classification['status'];
            $record->checkin_punctuality = $classification['punctuality'];
            $record->effective_checkin_time = $classification['effective_checkin_time'];
        }
        $holiday = AttendanceRules::holidayOn($day);
        if ($holiday) {
            $record->holiday_id = $holiday->id;
            $record->is_holiday_work = true;
        }
        $record->check_in = $in;
        $record->check_out = $out;
        $record->note = trim('Koreksi lupa absen #'.$item->id.' '.($shift['original_status'] === 'alpha' ? '' : $record->note));
        $record->save();
        $item->attendance_id = $record->id;
        $item->approved_in = $in;
        $item->approved_out = $out;
    }

    private function ensure(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['attendance' => $message]);
        }
    }
}

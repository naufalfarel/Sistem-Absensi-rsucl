<?php

namespace App\Http\Controllers;

use App\Models\AttendanceCorrection;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\User;
use App\Services\AttendanceCorrectionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AttendanceCorrectionController extends Controller
{
    public function __construct(private AttendanceCorrectionService $service) {}

    private function applicant(User $user): Employee
    {
        abort_unless(! $user->isAdmin() && $user->employee?->status === 'active', 403, 'Akun pegawai tidak aktif.');

        return $user->employee;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($request->boolean('personal') || $user->isAdmin(), 403);
        $query = $request->boolean('personal')
            ? AttendanceCorrection::where('employee_id', $this->applicant($user)->id)
            : AttendanceCorrection::query();

        return response()->json(['data' => $query->with(['employee:id,user_id', 'employee.user:id,name',
            'department:id,name', 'hr:id,name'])->latest('id')->get()]);
    }

    public function count()
    {
        return ['count' => AttendanceCorrection::where('status', 'pending_hr')->count()];
    }

    public function preview(Request $request)
    {
        $employee = $this->applicant($request->user());
        $input = $request->validate(['work_date' => 'required|date_format:Y-m-d|before_or_equal:today']);
        $day = Carbon::parse($input['work_date']);

        return [
            'shifts' => $this->service->shifts($employee, $day),
            'used' => $this->service->used($employee, $day),
            'limit' => AttendanceCorrectionService::LIMIT,
            'exists' => AttendanceCorrection::where('employee_id', $employee->id)
                ->where('work_date', $input['work_date'])->where('status', '!=', 'rejected')->exists(),
        ];
    }

    public function photo(Request $request, AttendanceCorrection $correction)
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || $correction->employee?->user_id === $user->id, 403);

        $path = $request->boolean('second') ? $correction->second_photo_path : $correction->photo_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $employee = $this->applicant($user);
        $photoRules = 'image|mimes:jpg,jpeg,png,webp|max:5120';
        $input = $request->validate([
            'work_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'schedule_id' => 'required|integer',
            'check_in' => 'nullable|date_format:H:i', 'check_out' => 'nullable|date_format:H:i',
            'reason' => 'required|string|max:500',
            'photo' => 'required|'.$photoRules,
            'photo_out' => 'nullable|'.$photoRules,
        ], [
            'photo.required' => 'Foto bukti wajib dilampirkan.',
            'photo.max' => 'Ukuran foto maksimal 5 MB.',
            'photo_out.max' => 'Ukuran foto pulang maksimal 5 MB.',
            'photo_out.image' => 'Bukti pulang harus berupa foto.',
        ]);
        $paths = [];
        try {
            DB::transaction(function () use ($employee, $user, $input, &$paths) {
                $employee = Employee::lockForUpdate()->findOrFail($employee->id);
                $data = $this->service->prepare($employee, $input);
                // The original photo field holds the only proof or the arrival proof for a pair.
                $both = ! $data['original_in'] && ! $data['original_out'];
                $out = $input['photo_out'] ?? null;
                if ($both && ! $out) {
                    throw ValidationException::withMessages(['photo_out' => 'Lampirkan foto bukti pulang juga.']);
                }
                if (! $both && $out) {
                    throw ValidationException::withMessages(['photo_out' => 'Cukup satu foto untuk satu jam yang belum tercatat.']);
                }
                if ($out && hash_file('sha256', $input['photo']->path()) === hash_file('sha256', $out->path())) {
                    throw ValidationException::withMessages(['photo_out' => 'Gunakan foto yang berbeda untuk bukti masuk dan pulang.']);
                }
                foreach (array_filter([$input['photo'], $out]) as $file) {
                    $path = $file->store('attendance-corrections', 'local');
                    abort_unless($path, 500, 'Foto gagal disimpan.');
                    $paths[] = $path;
                }
                $item = AttendanceCorrection::create($data + [
                    'employee_id' => $employee->id, 'department_id' => $employee->department_id,
                    'by_pj' => $user->isPjBagian(), 'work_date' => $input['work_date'],
                    'reason' => $input['reason'], 'photo_path' => $paths[0],
                    'second_photo_path' => $paths[1] ?? null,
                    'status' => 'pending_hr',
                ]);
                $this->notify($item, $this->hrIds(), $user->name.' mengajukan koreksi absensi.');
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($paths);
            throw $e;
        }

        return response()->json(['success' => true], 201);
    }

    public function review(Request $request, int $id)
    {
        $user = $request->user();
        $input = $request->validate([
            'action' => 'required|in:approve,reject',
            'note' => 'required_if:action,reject|nullable|string|max:500',
            'check_in' => 'nullable|date_format:H:i',
            'check_out' => 'nullable|date_format:H:i',
        ]);
        DB::transaction(function () use ($id, $user, $input) {
            $item = AttendanceCorrection::lockForUpdate()->findOrFail($id);
            $employee = Employee::lockForUpdate()->findOrFail($item->employee_id);
            abort_if($employee->user_id === $user->id, 403);
            abort_unless($item->status === 'pending_hr', 409, 'Pengajuan sudah diproses.');
            $approve = $input['action'] === 'approve';
            $item->hr_id = $user->id;
            $item->hr_at = now();
            $item->hr_note = $input['note'] ?? null;
            if ($approve) {
                $this->service->apply($item, $employee, $input);
            }
            $item->status = $approve ? 'approved' : 'rejected';
            $item->save();
            $this->notify($item, [$employee->user_id], $approve
                ? 'HRD menyetujui koreksi. Absensi sudah diperbarui.'
                : 'Koreksi ditolak. Lihat alasan di menu Lupa Absen.');
        });

        return ['success' => true];
    }

    private function hrIds(): array
    {
        return User::whereIn('role', ['admin', 'super_admin'])->pluck('id')->all();
    }

    private function notify(AttendanceCorrection $item, array $ids, string $body): void
    {
        foreach ($ids as $id) {
            Notification::create([
                'user_id' => $id, 'title' => 'Lupa Absen · '.Carbon::parse($item->work_date)->format('d/m/Y'),
                'body' => $body, 'type' => 'attendance', 'data' => [
                    'correction_id' => $item->id,
                ],
            ]);
        }
    }
}

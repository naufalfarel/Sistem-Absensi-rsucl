<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssignmentLetter;
use App\Models\Employee;
use App\Models\User;
use App\Models\Notification;
use App\Http\Requests\StoreAssignmentLetterRequest;
use App\Http\Requests\UpdateAssignmentLetterStatusRequest;
use App\Http\Resources\AssignmentLetterResource;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Carbon\Carbon;

class AssignmentLetterController extends Controller
{
    /**
     * Menampilkan daftar pengajuan / penerbitan surat tugas.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Mode Personal: jika pengguna bukan admin ATAU ada parameter ?personal=1
        if (!$user->isAdmin() || $request->boolean('personal')) {
            $query = AssignmentLetter::with(['user', 'employee.user', 'employee.department', 'reviewer'])
                ->orderBy('created_at', 'desc');

            if ($request->filled('status') && $request->input('status') !== 'all') {
                $query->where('status', $request->input('status'));
            }

            $letters = $query->get()
                ->filter(fn (AssignmentLetter $letter) => $letter->isAssignedToUser($user))
                ->values();

            return response()->json([
                'success' => true,
                'data'    => AssignmentLetterResource::collection($letters),
                'meta'    => [
                    'current_page' => 1,
                    'last_page'    => 1,
                    'per_page'     => count($letters),
                    'total'        => count($letters),
                ]
            ]);
        }

        // Mode Admin: memuat semua pengajuan surat tugas masuk dengan filter
        $query = AssignmentLetter::with(['user', 'employee.user', 'employee.department', 'reviewer'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('start_date')) {
            $query->whereDate('start_date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('end_date', '<=', $request->input('end_date'));
        }

        if ($request->filled('department_id')) {
            $query->whereHas('employee', function ($q) use ($request) {
                $q->where('department_id', $request->input('department_id'));
            });
        }

        $perPage = (int) $request->query('per_page', 15);
        if ($perPage < 1) {
            $perPage = 15;
        }
        $perPage = min($perPage, $user->isAdmin() ? 10000 : 100);

        $needsCollectionFilter = $request->filled('user_id') || $request->filled('search');

        if ($needsCollectionFilter) {
            $targetUser = $request->filled('user_id')
                ? User::with('employee')->find((int) $request->input('user_id'))
                : null;
            $searchLower = $request->filled('search')
                ? mb_strtolower(trim((string) $request->input('search')), 'UTF-8')
                : null;

            $filtered = $query->get()->filter(function (AssignmentLetter $letter) use ($targetUser, $request, $searchLower) {
                if ($request->filled('user_id')) {
                    if (!$targetUser || !$letter->isAssignedToUser($targetUser)) {
                        return false;
                    }
                }

                if ($searchLower !== null && $searchLower !== '') {
                    $haystacks = [
                        $letter->title,
                        $letter->letter_number,
                        $letter->user?->name,
                        $letter->user?->nik_ktp,
                        $letter->employee?->nik_ktp,
                        $letter->employee?->user?->name,
                    ];
                    foreach ($letter->assigned_employees ?? [] as $ae) {
                        $haystacks[] = $ae['name'] ?? null;
                        $haystacks[] = $ae['unit_kerja'] ?? null;
                    }
                    $matched = collect($haystacks)->contains(function ($val) use ($searchLower) {
                        return !empty($val) && str_contains(mb_strtolower((string) $val, 'UTF-8'), $searchLower);
                    });
                    if (!$matched) {
                        return false;
                    }
                }

                return true;
            })->values();

            $currentPage = max(1, (int) $request->query('page', 1));
            $paginated = new LengthAwarePaginator(
                $filtered->forPage($currentPage, $perPage)->values(),
                $filtered->count(),
                $perPage,
                $currentPage,
                ['path' => LengthAwarePaginator::resolveCurrentPath()]
            );
        } else {
            $paginated = $query->paginate($perPage);
        }

        return response()->json([
            'success' => true,
            'data'    => AssignmentLetterResource::collection($paginated->items()),
            'meta'    => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
            ]
        ]);
    }

    /**
     * Mengambil daftar seluruh pengguna yang dapat ditugaskan pada Surat Tugas
     * (Pegawai aktif, PJ Bagian, Admin, dan Super Admin).
     */
    public function assignableUsers(Request $request)
    {
        if (!$request->user()->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $users = User::with(['employee.department', 'employee.position'])
            ->where('id', '<>', 9999)
            ->orderBy('name')
            ->get()
            ->filter(function (User $u) {
                if ($u->employee && $u->employee->status === 'inactive') {
                    return false;
                }
                return $u->isAdmin() || (bool) $u->employee;
            })
            ->values()
            ->map(function (User $u) {
                $emp = $u->employee;
                $defaultUnit = $u->isSuperAdmin()
                    ? 'Direksi / Super Admin'
                    : ($u->isAdmin() ? 'Administrator / HRD' : 'Umum');
                $defaultJabatan = $u->isSuperAdmin()
                    ? 'Super Admin'
                    : ($u->isAdmin() ? 'Administrator' : 'Staf');

                return [
                    'user_id'     => $u->id,
                    'employee_id' => $emp?->id,
                    'name'        => $u->name,
                    'role'        => $u->role,
                    'nik_ktp'     => $emp?->nik_ktp ?? $u->nik_ktp,
                    'unit_kerja'  => $emp?->department?->name ?? $defaultUnit,
                    'jabatan'     => $emp?->position?->name ?? $defaultJabatan,
                ];
            });

        return response()->json([
            'success' => true,
            'data'    => $users,
        ]);
    }

    /**
     * Menyimpan pengajuan surat tugas dari Pegawai (Skenario 1 - Step 1).
     */
    public function store(StoreAssignmentLetterRequest $request)
    {
        $employee = $request->user()->employee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan.'], 404);
        }

        $validated = $request->validated();

        // 1. Unggah dokumen pendukung jika ada
        $documentUrl = null;
        if ($request->hasFile('document')) {
            $file = $request->file('document');
            $fileName = 'assignment_request_' . $employee->id . '_' . time() . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs('assignment-letters', $fileName, 'public');
            $documentUrl = '/storage/' . $path;
        }

        // 2. Unggah foto bukti kehadiran / foto kegiatan (opsional/tambahan)
        $attendanceProofUrl = null;
        if ($request->hasFile('attendance_proof')) {
            $proofFile = $request->file('attendance_proof');
            $proofName = 'assignment_proof_' . $employee->id . '_' . time() . '.' . $proofFile->getClientOriginalExtension();
            $proofPath = $proofFile->storeAs('assignment-proofs', $proofName, 'public');
            $attendanceProofUrl = '/storage/' . $proofPath;
        }

        $letter = AssignmentLetter::create([
            'employee_id'          => $employee->id,
            'user_id'              => $request->user()->id,
            'source'               => 'employee_request',
            'letter_number'        => $validated['letter_number'] ?? null,
            'title'                => $validated['title'],
            'issuing_institution'  => $validated['issuing_institution'],
            'purpose'              => $validated['purpose'],
            'start_date'           => $validated['start_date'],
            'end_date'             => $validated['end_date'],
            'assigned_user_ids'    => [$request->user()->id],
            'document_url'         => $documentUrl,
            'attendance_proof_url' => $attendanceProofUrl,
            'status'               => 'pending',
        ]);

        // Kirim Notifikasi ke Pemohon
        Notification::create([
            'user_id' => $request->user()->id,
            'title'   => 'Pengajuan Surat Tugas Terkirim',
            'body'    => "Pengajuan surat tugas untuk kegiatan '{$letter->title}' berhasil terkirim dan menunggu persetujuan/balasan dari Admin.",
            'type'    => 'assignment_letter',
            'data'    => ['assignment_letter_id' => $letter->id],
        ]);

        // Kirim Notifikasi ke Admin
        $admins = User::whereIn('role', ['admin', 'super_admin'])->get();
        foreach ($admins as $admin) {
            Notification::create([
                'user_id' => $admin->id,
                'title'   => 'Pengajuan Surat Tugas Baru',
                'body'    => "Pegawai " . ($request->user()->name) . " mengajukan surat tugas baru untuk '{$letter->title}'.",
                'type'    => 'assignment_letter',
                'data'    => ['assignment_letter_id' => $letter->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan surat tugas berhasil dikirim.',
            'data'    => new AssignmentLetterResource($letter->load(['user', 'employee.user', 'employee.department', 'reviewer'])),
        ], 201);
    }

    /**
     * Menerbitkan Surat Tugas Langsung oleh Admin kepada User / Pegawai (Skenario 2 - Step 1).
     */
    public function adminStore(Request $request)
    {
        if (!$request->user()->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $validated = $request->validate([
            'employee_id'                       => 'nullable|exists:employees,id',
            'user_id'                           => 'nullable|exists:users,id',
            'director_type'                     => 'required|in:rs_director,pt_director',
            'letter_number_seq'                 => 'required|integer|min:1|max:999',
            'letter_date'                       => 'required|date',
            'title'                             => 'required|string|max:200',
            'issuing_institution'               => 'nullable|string|max:200',
            'purpose'                           => 'nullable|string|max:1000',
            'travel_purpose'                    => 'required|string|max:500',
            'travel_date'                       => 'required|string|max:100',
            'travel_time'                       => 'required|string|max:100',
            'travel_place'                      => 'required|string|max:500',
            'assigned_employees'                => 'required|array|min:1',
            'assigned_employees.*.name'         => 'required|string|max:200',
            'assigned_employees.*.unit_kerja'   => 'nullable|string|max:200',
            'assigned_employees.*.jabatan'      => 'nullable|string|max:200',
            'assigned_employees.*.employee_id'  => 'nullable|integer|exists:employees,id',
            'assigned_employees.*.user_id'      => 'nullable|integer|exists:users,id',
            'start_date'                        => 'nullable|date',
            'end_date'                          => 'nullable|date|after_or_equal:start_date',
            'admin_note'                        => 'nullable|string|max:255',
            'document'                          => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        // Normalisasi daftar assigned_employees agar setiap item memiliki user_id & employee_id (jika ada)
        $normalizedAssigned = [];
        foreach ($validated['assigned_employees'] as $ae) {
            $rowUserId = !empty($ae['user_id']) ? (int) $ae['user_id'] : null;
            $rowEmpId = !empty($ae['employee_id']) ? (int) $ae['employee_id'] : null;

            if ($rowUserId && !$rowEmpId) {
                $targetUser = User::with('employee')->find($rowUserId);
                $rowEmpId = $targetUser?->employee?->id;
            } elseif ($rowEmpId && !$rowUserId) {
                $targetEmp = Employee::find($rowEmpId);
                $rowUserId = $targetEmp?->user_id ? (int) $targetEmp->user_id : null;
            }

            $normalizedAssigned[] = [
                'name'        => $ae['name'],
                'unit_kerja'  => $ae['unit_kerja'] ?? null,
                'jabatan'     => $ae['jabatan'] ?? null,
                'employee_id' => $rowEmpId,
                'user_id'     => $rowUserId,
            ];
        }

        $primaryUserId = !empty($validated['user_id']) ? (int) $validated['user_id'] : null;
        $primaryEmployeeId = !empty($validated['employee_id']) ? (int) $validated['employee_id'] : null;

        if ($primaryUserId && !$primaryEmployeeId) {
            $primaryUser = User::with('employee')->find($primaryUserId);
            $primaryEmployeeId = $primaryUser?->employee?->id;
        } elseif ($primaryEmployeeId && !$primaryUserId) {
            $primaryEmployee = Employee::find($primaryEmployeeId);
            $primaryUserId = $primaryEmployee?->user_id ? (int) $primaryEmployee->user_id : null;
        }

        if (!$primaryUserId) {
            $firstWithUser = collect($normalizedAssigned)->first(fn ($item) => !empty($item['user_id']));
            $primaryUserId = $firstWithUser['user_id'] ?? null;
        }
        if (!$primaryEmployeeId) {
            $firstWithEmp = collect($normalizedAssigned)->first(fn ($item) => !empty($item['employee_id']));
            $primaryEmployeeId = $firstWithEmp['employee_id'] ?? null;
        }

        if (!$primaryUserId && !$primaryEmployeeId) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih minimal satu pengguna (admin atau pegawai) dari sistem yang ditugaskan.',
            ], 422);
        }

        $assignedUserIds = collect([$primaryUserId])
            ->merge(collect($normalizedAssigned)->pluck('user_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $documentUrl = null;
        if ($request->hasFile('document')) {
            $file = $request->file('document');
            $ownerTag = $primaryEmployeeId ?: ('user_' . $primaryUserId);
            $fileName = 'assignment_official_' . $ownerTag . '_' . time() . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs('assignment-letters', $fileName, 'public');
            $documentUrl = '/storage/' . $path;
        }

        // Auto-generate nomor surat
        $seq       = str_pad($validated['letter_number_seq'], 3, '0', STR_PAD_LEFT);
        $letterDt  = \Carbon\Carbon::parse($validated['letter_date']);
        $bulanRomawi = ['I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'][$letterDt->month - 1];
        $tahun       = $letterDt->year;
        $dirCode     = $validated['director_type'] === 'rs_director' ? 'RSUCL' : 'PTCLU';
        $letterNumber = "{$seq}/STU/DIR/{$dirCode}/{$bulanRomawi}/{$tahun}";

        $letter = AssignmentLetter::create([
            'employee_id'           => $primaryEmployeeId,
            'user_id'               => $primaryUserId,
            'source'                => 'admin_assignment',
            'director_type'         => $validated['director_type'],
            'letter_number'         => $letterNumber,
            'letter_number_seq'     => $validated['letter_number_seq'],
            'letter_date'           => $validated['letter_date'],
            'title'                 => $validated['title'],
            'issuing_institution'   => $validated['issuing_institution'] ?? 'Rumah Sakit Umum Cempaka Lima',
            'purpose'               => $validated['purpose'] ?? $validated['travel_purpose'],
            'travel_purpose'        => $validated['travel_purpose'],
            'travel_date'           => $validated['travel_date'],
            'travel_time'           => $validated['travel_time'],
            'travel_place'          => $validated['travel_place'],
            'assigned_employees'    => $normalizedAssigned,
            'assigned_user_ids'     => $assignedUserIds,
            'start_date'            => $validated['start_date'] ?? $letterDt->toDateString(),
            'end_date'              => $validated['end_date'] ?? $letterDt->toDateString(),
            'document_url'          => $documentUrl,
            'status'                => 'approved',
            'admin_note'            => $validated['admin_note'] ?? 'Diterbitkan langsung oleh Admin.',
            'reviewed_by'           => $request->user()->id,
            'reviewed_at'           => now(),
        ]);

        // Kirim notifikasi ke seluruh user yang ditugaskan (baik Admin maupun Pegawai/PJ)
        foreach ($assignedUserIds as $targetUserId) {
            Notification::create([
                'user_id' => $targetUserId,
                'title'   => 'Surat Tugas Resmi Diterbitkan',
                'body'    => "Admin telah menerbitkan surat tugas resmi untuk kegiatan '{$letter->title}'. Silakan cek di menu Surat Tugas.",
                'type'    => 'assignment_letter',
                'data'    => ['assignment_letter_id' => $letter->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Surat tugas berhasil diterbitkan untuk user yang ditugaskan.',
            'data'    => new AssignmentLetterResource($letter->load(['user', 'employee.user', 'employee.department', 'reviewer'])),
        ], 201);
    }


    /**
     * Menampilkan detail surat tugas.
     */
    public function show(Request $request, $id)
    {
        $letter = AssignmentLetter::with(['user', 'employee.user', 'employee.department', 'reviewer'])->findOrFail($id);
        $user = $request->user();

        if (!$user->isAdmin() && !$letter->isAssignedToUser($user)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Anda tidak ditugaskan pada surat tugas ini.'], 403);
        }

        return response()->json([
            'success' => true,
            'data'    => new AssignmentLetterResource($letter),
        ]);
    }

    /**
     * Mengunduh file surat tugas (lampiran/balasan terunggah, atau dokumen HTML cetak resmi untuk Surat Tugas Digital).
     */
    public function download(Request $request, $id)
    {
        $letter = AssignmentLetter::with(['user', 'employee.user', 'employee.department', 'reviewer'])->findOrFail($id);
        $user = $request->user();

        if (!$user->isAdmin() && !$letter->isAssignedToUser($user)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Anda tidak ditugaskan pada surat tugas ini.'], 403);
        }

        $safeSlug = Str::slug($letter->letter_number ?: $letter->title ?: ('surat-tugas-' . $letter->id), '_');

        if ($letter->document_url) {
            $relPath = ltrim(str_replace('/storage/', '', $letter->document_url), '/');
            if (Storage::disk('public')->exists($relPath)) {
                $ext = pathinfo($relPath, PATHINFO_EXTENSION) ?: 'pdf';
                return Storage::disk('public')->download($relPath, "Surat_Tugas_{$safeSlug}.{$ext}");
            }
        }

        if ($letter->source === 'admin_assignment' && $letter->director_type) {
            $html = $this->renderDigitalLetterHtml($letter);
            return response($html, 200, [
                'Content-Type'        => 'text/html; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="Surat_Tugas_' . $safeSlug . '.html"',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Dokumen surat tugas belum tersedia untuk diunduh.',
        ], 404);
    }

    /**
     * Menyetujui pengajuan surat tugas & mengirimkan file Surat Tugas resmi balasan (Admin - Skenario 1 Step 2).
     */
    public function approve($id, Request $request)
    {
        if (!$request->user()->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $letter = AssignmentLetter::findOrFail($id);

        $updateData = [
            'status'      => 'approved',
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'admin_note'  => $request->input('admin_note'),
        ];

        // Jika Admin mengunggah file Surat Tugas balasan resmi
        if ($request->hasFile('document')) {
            $file = $request->file('document');
            $ownerTag = $letter->employee_id ?: ('user_' . ($letter->user_id ?? $request->user()->id));
            $fileName = 'assignment_official_' . $ownerTag . '_' . time() . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs('assignment-letters', $fileName, 'public');
            $updateData['document_url'] = '/storage/' . $path;
        }

        $letter->update($updateData);

        // Kirim notifikasi ke penerima surat
        $targetUserId = $letter->user_id ?? $letter->employee?->user?->id;
        if ($targetUserId) {
            Notification::create([
                'user_id' => $targetUserId,
                'title'   => 'Surat Tugas Disetujui & Diterbitkan',
                'body'    => "Pengajuan surat tugas untuk kegiatan '{$letter->title}' telah disetujui. Dokumen Surat Tugas resmi sudah dapat diunduh.",
                'type'    => 'assignment_letter',
                'data'    => ['assignment_letter_id' => $letter->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan surat tugas berhasil disetujui.',
            'data'    => new AssignmentLetterResource($letter->load(['user', 'employee.user', 'employee.department', 'reviewer'])),
        ]);
    }

    /**
     * Menolak pengajuan surat tugas (Admin).
     */
    public function reject($id, UpdateAssignmentLetterStatusRequest $request)
    {
        $letter = AssignmentLetter::findOrFail($id);
        $validated = $request->validated();

        $letter->update([
            'status'      => 'rejected',
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'admin_note'  => $validated['admin_note'] ?? null,
        ]);

        // Kirim notifikasi ke pemohon
        $targetUserId = $letter->user_id ?? $letter->employee?->user?->id;
        if ($targetUserId) {
            Notification::create([
                'user_id' => $targetUserId,
                'title'   => 'Surat Tugas Ditolak',
                'body'    => "Pengajuan surat tugas Anda untuk kegiatan '{$letter->title}' ditolak oleh admin. Alasan: " . ($validated['admin_note'] ?? '-'),
                'type'    => 'assignment_letter',
                'data'    => ['assignment_letter_id' => $letter->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan surat tugas berhasil ditolak.',
            'data'    => new AssignmentLetterResource($letter->load(['user', 'employee.user', 'employee.department', 'reviewer'])),
        ]);
    }

    /**
     * Mengunggah Foto Kegiatan & Keterangan Laporan (User yang ditugaskan / Admin - Step 3).
     */
    public function uploadReport($id, Request $request)
    {
        $letter = AssignmentLetter::with(['user', 'employee.user'])->findOrFail($id);
        $user = $request->user();

        // Otorisasi: User yang ditugaskan atau Admin
        if (!$user->isAdmin() && !$letter->isAssignedToUser($user)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Anda tidak ditugaskan pada surat tugas ini.'], 403);
        }

        if (!in_array($letter->status, ['approved', 'completed'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Laporan kegiatan hanya dapat diunggah untuk surat tugas yang sudah aktif/disetujui.',
            ], 422);
        }

        $validated = $request->validate([
            'attendance_proof' => ($letter->attendance_proof_url ? 'nullable' : 'required') . '|file|mimes:jpg,jpeg,png,pdf|max:2048',
            'activity_notes'   => 'required|string|max:1000',
        ]);

        $updateData = [
            'activity_notes' => $validated['activity_notes'],
            'status'         => 'completed',
        ];

        // Unggah Foto Kegiatan / Bukti Kehadiran jika dikirim
        if ($request->hasFile('attendance_proof')) {
            $proofFile = $request->file('attendance_proof');
            $ownerTag = $letter->employee_id ?: ('user_' . $user->id);
            $proofName = 'assignment_report_' . $ownerTag . '_' . time() . '.' . $proofFile->getClientOriginalExtension();
            $proofPath = $proofFile->storeAs('assignment-proofs', $proofName, 'public');
            $updateData['attendance_proof_url'] = '/storage/' . $proofPath;
        }

        $letter->update($updateData);

        // Kirim notifikasi ke Admin
        $admins = User::whereIn('role', ['admin', 'super_admin'])->get();
        foreach ($admins as $admin) {
            Notification::create([
                'user_id' => $admin->id,
                'title'   => 'Laporan Surat Tugas Diunggah',
                'body'    => ($user->name ?? $letter->employee?->user?->name ?? 'Pegawai') . " telah mengunggah foto kegiatan & keterangan laporan untuk '{$letter->title}'.",
                'type'    => 'assignment_letter',
                'data'    => ['assignment_letter_id' => $letter->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Foto kegiatan & keterangan laporan berhasil disimpan. Status surat tugas: Selesai.',
            'data'    => new AssignmentLetterResource($letter->load(['user', 'employee.user', 'employee.department', 'reviewer'])),
        ]);
    }

    /**
     * Render dokumen HTML siap cetak/simpan PDF untuk Surat Tugas Digital.
     */
    private function renderDigitalLetterHtml(AssignmentLetter $letter): string
    {
        $isPt = $letter->director_type === 'pt_director';
        $dirName = $isPt ? 'Amir Hidayat, ST., MKM' : 'dr. Meri Lidiawati, MM, MKM, CHLQM';
        $dirUnit = $isPt ? 'PT. Cempaka Lima Utama' : 'Rumah Sakit Umum Cempaka Lima';
        $headerTitle = $isPt ? 'PT. CEMPAKA LIMA UTAMA' : 'PEMERINTAH PROVINSI ACEH';
        $suratDate = $letter->letter_date
            ? Carbon::parse($letter->letter_date)->locale('id')->translatedFormat('d F Y')
            : ($letter->start_date ? Carbon::parse($letter->start_date)->locale('id')->translatedFormat('d F Y') : '-');

        $rows = '';
        $employees = $letter->assigned_employees ?? [];
        if (empty($employees)) {
            $fallbackName = $letter->employee?->user?->name ?? $letter->user?->name ?? '-';
            $fallbackUnit = $letter->employee?->department?->name ?? '-';
            $fallbackPos  = $letter->employee?->position?->name ?? '-';
            $employees = [['name' => $fallbackName, 'unit_kerja' => $fallbackUnit, 'jabatan' => $fallbackPos]];
        }

        foreach ($employees as $idx => $emp) {
            $rows .= '<tr>'
                . '<td style="border:1px solid #000;padding:5px 8px;text-align:center;">' . ($idx + 1) . '.</td>'
                . '<td style="border:1px solid #000;padding:5px 8px;">' . e($emp['name'] ?? '-') . '</td>'
                . '<td style="border:1px solid #000;padding:5px 8px;text-align:center;">' . e($emp['unit_kerja'] ?? '-') . '</td>'
                . '<td style="border:1px solid #000;padding:5px 8px;">' . e($emp['jabatan'] ?? '-') . '</td>'
                . '</tr>';
        }

        $letterNumber = e($letter->letter_number ?? '___/STU/DIR/___/___/____');
        $travelPurpose = e($letter->travel_purpose ?? $letter->purpose ?? '-');
        $travelDate = e($letter->travel_date ?? '-');
        $travelTime = e($letter->travel_time ?? '-');
        $travelPlace = nl2br(e($letter->travel_place ?? '-'));

        return <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <title>Surat Tugas - {$letterNumber}</title>
  <style>
    body { font-family: 'Times New Roman', Times, serif; font-size: 12pt; color: #000; margin: 24px 36px; }
    .kop { text-align: center; border-bottom: 3px double #000; padding-bottom: 10px; margin-bottom: 18px; }
    .kop .sub { font-size: 13pt; font-weight: bold; color: #16A34A; text-transform: uppercase; }
    .kop .rs { font-size: 16pt; font-weight: bold; color: #DC2626; text-transform: uppercase; margin-top: 2px; }
    .kop .addr { font-size: 9.5pt; margin-top: 4px; }
    .title { text-align: center; margin-bottom: 14px; }
    .title h1 { font-size: 13pt; text-decoration: underline; margin: 0; }
    .title p { font-size: 11pt; margin: 3px 0 0; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
    td, th { padding: 4px 6px; vertical-align: top; }
    .sign { display: flex; justify-content: flex-end; margin-top: 24px; }
    .sign-box { text-align: center; min-width: 220px; }
  </style>
</head>
<body>
  <div class="kop">
    <div class="sub">{$headerTitle}</div>
    <div class="rs">RUMAH SAKIT UMUM CEMPAKA LIMA</div>
    <div class="addr">Jl. Politeknik No. 23, Beurawe, Kec. Kuta Alam, Banda Aceh 23124</div>
  </div>
  <div class="title">
    <h1>SURAT TUGAS</h1>
    <p>Nomor : {$letterNumber}</p>
  </div>
  <p>Yang bertanda tangan di bawah ini :</p>
  <table>
    <tr><td style="width:120px;">Nama</td><td style="width:12px;">:</td><td><strong>{$dirName}</strong></td></tr>
    <tr><td>Jabatan</td><td>:</td><td>Direktur</td></tr>
    <tr><td>Unit Kerja</td><td>:</td><td>{$dirUnit}</td></tr>
  </table>
  <p>Dengan ini menugaskan :</p>
  <table>
    <thead>
      <tr>
        <th style="border:1px solid #000;width:36px;">No</th>
        <th style="border:1px solid #000;">Nama</th>
        <th style="border:1px solid #000;">Pangkat/Unit Kerja</th>
        <th style="border:1px solid #000;">Jabatan</th>
      </tr>
    </thead>
    <tbody>{$rows}</tbody>
  </table>
  <table>
    <tr><td style="width:150px;">Maksud Perjalanan</td><td style="width:12px;">:</td><td>{$travelPurpose}</td></tr>
    <tr><td>Hari/Tanggal</td><td>:</td><td>{$travelDate}</td></tr>
    <tr><td>Pukul</td><td>:</td><td>{$travelTime}</td></tr>
    <tr><td>Tempat</td><td>:</td><td>{$travelPlace}</td></tr>
  </table>
  <p>Demikian surat tugas ini kami buat untuk dapat dipergunakan dan dilaksanakan dengan sebaik-baiknya.</p>
  <div class="sign">
    <div class="sign-box">
      <div>Banda Aceh, {$suratDate}</div>
      <div style="margin-bottom:48px;">Rumah Sakit Umum Cempaka Lima</div>
      <div><strong><u>{$dirName}</u></strong></div>
      <div>Direktur</div>
    </div>
  </div>
</body>
</html>
HTML;
    }

    /**
     * Membatalkan pengajuan surat tugas oleh pegawai sendiri jika belum disetujui.
     */
    public function cancel(Request $request, $id)
    {
        $user     = $request->user();
        $employee = $user->employee;
        $letter   = AssignmentLetter::findOrFail($id);

        if (!$employee || $letter->employee_id !== $employee->id) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki akses untuk membatalkan pengajuan ini.'], 403);
        }

        if ($letter->source !== 'employee_request' || $letter->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan surat tugas yang sudah disetujui tidak dapat dibatalkan oleh pegawai.',
            ], 422);
        }

        if ($letter->document_url) {
            $path = str_replace('/storage/', '', $letter->document_url);
            Storage::disk('public')->delete($path);
        }

        $letter->delete();

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan surat tugas berhasil dibatalkan.',
        ]);
    }

    /**
     * Menghapus surat tugas (Admin).
     */
    public function destroy(Request $request, $id)
    {
        if (!$request->user()->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $letter = AssignmentLetter::findOrFail($id);

        // Hapus file dokumen pendukung jika ada
        if ($letter->document_url) {
            $path = str_replace('/storage/', '', $letter->document_url);
            Storage::disk('public')->delete($path);
        }

        // Hapus file bukti kehadiran jika ada
        if ($letter->attendance_proof_url) {
            $path = str_replace('/storage/', '', $letter->attendance_proof_url);
            Storage::disk('public')->delete($path);
        }

        $letter->delete();

        return response()->json([
            'success' => true,
            'message' => 'Surat tugas berhasil dihapus.',
        ]);
    }
}

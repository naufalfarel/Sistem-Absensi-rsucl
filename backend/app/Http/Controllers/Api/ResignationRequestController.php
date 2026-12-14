<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ResignationRequest;
use App\Models\Employee;
use App\Models\User;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ResignationRequestController extends Controller
{
    /**
     * Menampilkan daftar pengajuan surat pengunduran diri.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Sinkronkan status akun pegawai yang pengunduran dirinya sudah disetujui dan memasuki tanggal efektif
        ResignationRequest::deactivateDueResignations();

        // Mode Personal: jika pengguna bukan admin & bukan pj_bagian, ATAU meminta data personal (?personal=1)
        if ((!$user->isAdmin() && !$user->isPjBagian()) || $request->boolean('personal')) {
            $employee = $user->employee;
            if (!$employee) {
                return response()->json([
                    'success' => true,
                    'data'    => [],
                    'meta'    => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0]
                ]);
            }

            $query = ResignationRequest::with(['employee.user', 'employee.department', 'reviewer', 'pjReviewer'])
                ->where('employee_id', $employee->id)
                ->orderBy('created_at', 'desc');

            if ($request->filled('status') && $request->input('status') !== 'all') {
                $query->where('status', $request->input('status'));
            }

            $items = $query->get();

            return response()->json([
                'success' => true,
                'data'    => $items,
                'meta'    => [
                    'current_page' => 1,
                    'last_page'    => 1,
                    'per_page'     => count($items),
                    'total'        => count($items),
                ]
            ]);
        }

        // Mode Admin / PJ Bagian: memuat pengajuan pengunduran diri dengan filter
        $query = ResignationRequest::with(['employee.user', 'employee.department', 'reviewer', 'pjReviewer'])
            ->orderBy('created_at', 'desc');
        if ($user->isPjBagian()) {
            $deptIds = $user->getPjDepartmentIds();
            if (empty($deptIds)) {
                return response()->json(['success' => false, 'message' => 'PJ Bagian belum ditugaskan ke departemen.'], 422);
            }
            $query->whereHas('employee', function ($q) use ($deptIds) {
                $q->whereIn('department_id', $deptIds);
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('department_id')) {
            $query->whereHas('employee', function ($q) use ($request) {
                $q->where('department_id', $request->input('department_id'));
            });
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->whereHas('employee', function ($q) use ($search) {
                $q->where('nik_ktp', 'like', "%{$search}%")
                  ->orWhereHas('user', function ($qu) use ($search) {
                      $qu->where('name', 'like', "%{$search}%");
                  });
            });
        }

        $perPage = (int) $request->query('per_page', 15);
        if ($perPage < 1) {
            $perPage = 15;
        }
        $perPage = min($perPage, $user->isAdmin() ? 10000 : 100);

        $paginated = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => $paginated->items(),
            'meta'    => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
            ]
        ]);
    }

    /**
     * Menyimpan pengajuan surat pengunduran diri baru (Pegawai / PJ Bagian).
     */
    public function store(Request $request)
    {
        $employee = $request->user()->employee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan.'], 404);
        }

        // Cek apakah sudah ada pengajuan aktif/pending yang masih berjalan
        $activePending = ResignationRequest::where('employee_id', $employee->id)
            ->whereIn('status', ['pending', 'approved'])
            ->first();

        if ($activePending) {
            return response()->json([
                'success' => false,
                'message' => 'Anda sudah memiliki pengajuan pengunduran diri yang sedang aktif atau diproses.',
            ], 422);
        }

        $validated = $request->validate([
            'effective_date' => 'required|date',
            'reason'         => 'required|string|min:10|max:2000',
            'attachment'     => 'required|file|mimes:pdf|max:5120',
        ]);

        $requestDate   = Carbon::today();
        $effectiveDate = Carbon::parse($validated['effective_date'])->startOfDay();

        // VALIDASI ATURAN MINIMAL 30 HARI (ONE MONTH NOTICE)
        $minEffectiveDate = $requestDate->copy()->addDays(30);
        if ($effectiveDate->lt($minEffectiveDate)) {
            return response()->json([
                'success' => false,
                'message' => 'Sesuai kebijakan One Month Notice, Tanggal Efektif Berhenti wajib minimal 30 hari (1 bulan) sejak tanggal pengajuan (Minimal: ' . $minEffectiveDate->translatedFormat('d F Y') . ').',
            ], 422);
        }

        $noticeDays = (int) $requestDate->diffInDays($effectiveDate);

        // Unggah dokumen pendukung jika ada
        $attachmentUrl = null;
        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');
            $fileName = 'resignation_' . $employee->id . '_' . time() . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs('resignation-documents', $fileName, 'public');
            $attachmentUrl = '/storage/' . $path;
        }
        // Cari semua PJ Bagian yang bertanggung jawab atas departemen karyawan ini
        // Konsisten dengan User::getPjDepartmentIds(): utamakan pivot pjDepartments, fallback pj_bagian_department_id jika pivot kosong.
        $pjBagians = collect();
        if ($employee->department_id) {
            $pjBagians = User::where('role', 'pj_bagian')
                ->where(function ($q) use ($employee) {
                    $q->whereHas('pjDepartments', function ($dq) use ($employee) {
                        $dq->where('departments.id', $employee->department_id);
                    })->orWhere(function ($lq) use ($employee) {
                        $lq->whereDoesntHave('pjDepartments')
                           ->where('pj_bagian_department_id', $employee->department_id);
                    });
                })
                ->get();
        }

        $targetPjs = $pjBagians->filter(fn ($pj) => (int) $pj->id !== (int) $request->user()->id)->values();

        // Tentukan pj_status secara otomatis
        $pjStatus = 'pending';
        $pjReviewedBy = null;
        $pjReviewedAt = null;
        $pjNote = null;

        if ($targetPjs->isEmpty()) {
            $pjStatus = 'approved';
            $pjReviewedBy = $request->user()->id;
            $pjReviewedAt = now();
            $pjNote = 'Disetujui otomatis (diajukan oleh PJ Bagian / Departemen tanpa PJ)';
        }

        $resignation = ResignationRequest::create([
            'employee_id'    => $employee->id,
            'request_date'   => $requestDate->format('Y-m-d'),
            'effective_date' => $effectiveDate->format('Y-m-d'),
            'notice_days'    => $noticeDays,
            'reason'         => $validated['reason'],
            'attachment_url' => $attachmentUrl,
            'posisi'         => $employee->position?->name ?? 'Staf',
            'unit_kerja'     => $employee->department?->name ?? 'RSU Cempaka Lima',
            'status'         => 'pending',
            'pj_status'      => $pjStatus,
            'pj_reviewed_by' => $pjReviewedBy,
            'pj_reviewed_at' => $pjReviewedAt,
            'pj_note'        => $pjNote,
        ]);

        // Notifikasi untuk Pemohon
        $applicantBody = $pjStatus === 'approved' 
            ? "Pengajuan surat pengunduran diri Anda (Efektif: {$effectiveDate->format('d/m/Y')}) telah diajukan dan diteruskan ke Admin."
            : "Pengajuan surat pengunduran diri Anda (Efektif: {$effectiveDate->format('d/m/Y')}) telah berhasil dikirim dan menunggu konfirmasi PJ Bagian atau peninjauan Admin.";
        
        Notification::create([
            'user_id' => $request->user()->id,
            'title'   => 'Pengajuan Pengunduran Diri Terkirim',
            'body'    => $applicantBody,
            'type'    => 'resignation',
            'data'    => ['resignation_id' => $resignation->id],
        ]);

        if ($pjStatus === 'approved') {
            // Notifikasi untuk Admin & Super Admin
            $admins = User::whereIn('role', ['admin', 'super_admin'])->get();
            foreach ($admins as $admin) {
                Notification::create([
                    'user_id' => $admin->id,
                    'title'   => 'Pengajuan Resign Baru (Di-ACC PJ)',
                    'body'    => "Pegawai " . ($request->user()->name) . " mengajukan pengunduran diri efektif per " . $effectiveDate->format('d/m/Y') . " (Notice: {$noticeDays} hari). Pengajuan telah disetujui PJ Bagian.",
                    'type'    => 'resignation',
                    'data'    => ['resignation_id' => $resignation->id],
                ]);
            }
        } else {
            // Notifikasi untuk setiap PJ Bagian pengawas unit kerja terkait
            foreach ($targetPjs as $pjBagian) {
                Notification::create([
                    'user_id' => $pjBagian->id,
                    'title'   => 'Pengajuan Resign Baru Staf',
                    'body'    => "Staf Anda " . ($request->user()->name) . " mengajukan pengunduran diri efektif per " . $effectiveDate->format('d/m/Y') . " dan membutuhkan konfirmasi Anda.",
                    'type'    => 'resignation',
                    'data'    => ['resignation_id' => $resignation->id],
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Surat pengunduran diri berhasil diajukan.',
            'data'    => $resignation->load(['employee.user', 'employee.department']),
        ], 201);
    }

    /**
     * Membatalkan pengajuan pengunduran diri oleh pegawai sendiri jika masih pending.
     */
    public function cancel(Request $request, $id)
    {
        $user     = $request->user();
        $employee = $user->employee;
        $resignation = ResignationRequest::findOrFail($id);

        if (!$employee || $resignation->employee_id !== $employee->id) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        if ($resignation->status !== 'pending' || $resignation->pj_status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan yang sudah disetujui atau ditolak tidak dapat dibatalkan.',
            ], 422);
        }

        if ($resignation->attachment_url) {
            $path = str_replace('/storage/', '', $resignation->attachment_url);
            Storage::disk('public')->delete($path);
        }

        $resignation->delete();

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan pengunduran diri telah berhasil dibatalkan.',
        ]);
    }

    /**
     * Meninjau / Memproses persetujuan pengunduran diri oleh Admin / HRD.
     */
    public function review(Request $request, $id)
    {
        if (!$request->user()->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Fitur ini khusus Administrator/HRD.'], 403);
        }

        $request->validate([
            'status'     => 'required|in:approved,rejected',
            'admin_note' => 'nullable|string|max:1000',
        ]);

        $resignation = ResignationRequest::with(['employee.user'])->findOrFail($id);
        $status      = $request->input('status');
        $adminNote   = $request->input('admin_note');

        // Jika admin memproses langsung saat pj_status masih pending, setel pj_status secara otomatis
        $pjStatus = $resignation->pj_status;
        $pjReviewedBy = $resignation->pj_reviewed_by;
        $pjReviewedAt = $resignation->pj_reviewed_at;
        $pjNote = $resignation->pj_note;

        if ($pjStatus === 'pending') {
            $pjStatus = $status;
            $pjReviewedBy = $request->user()->id;
            $pjReviewedAt = now();
            $pjNote = filled($adminNote)
                ? $adminNote
                : ($status === 'approved' ? 'Disetujui langsung oleh Admin' : 'Ditolak langsung oleh Admin');
        }

        $resignation->update([
            'status'         => $status,
            'reviewed_by'    => $request->user()->id,
            'reviewed_at'    => now(),
            'admin_note'     => $adminNote,
            'pj_status'      => $pjStatus,
            'pj_reviewed_by' => $pjReviewedBy,
            'pj_reviewed_at' => $pjReviewedAt,
            'pj_note'        => $pjNote,
        ]);

        // Jika sudah disetujui dan tanggal efektif berhenti (masa 30 hari) sudah tiba/lewat, nonaktifkan akun otomatis
        if ($status === 'approved' && $resignation->isDeactivationDue()) {
            $resignation->deactivateEmployeeAccount();
        }

        // Kirim Notifikasi ke Pemohon
        if ($resignation->employee && $resignation->employee->user) {
            $statusLabel = $status === 'approved' ? 'DISETUJUI' : 'DITOLAK';
            Notification::create([
                'user_id' => $resignation->employee->user->id,
                'title'   => "Pengajuan Resign {$statusLabel}",
                'body'    => "Pengajuan pengunduran diri Anda per " . Carbon::parse($resignation->effective_date)->format('d/m/Y') . " telah {$statusLabel} oleh HRD/Admin. " . ($adminNote ? "Catatan: {$adminNote}" : ''),
                'type'    => 'resignation',
                'data'    => ['resignation_id' => $resignation->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Status pengunduran diri berhasil diperbarui.',
            'data'    => $resignation->load(['employee.user', 'employee.department', 'reviewer', 'pjReviewer']),
        ]);
    }

    /**
     * Meninjau / Memproses persetujuan pengunduran diri oleh PJ Bagian.
     */
    public function pjReview(Request $request, $id)
    {
        $user = $request->user();
        if (!$user->isPjBagian()) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Fitur ini khusus PJ Bagian.'], 403);
        }

        $request->validate([
            'status'  => 'required|in:approved,rejected',
            'pj_note' => 'nullable|string|max:1000',
        ]);

        $resignation = ResignationRequest::with(['employee.user'])->findOrFail($id);
        $status      = $request->input('status');
        $pjNote      = $request->input('pj_note');

        // PJ Bagian tidak boleh approve/reject pengajuan miliknya sendiri
        if ($resignation->employee && $resignation->employee->user_id === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak dapat memproses pengajuan resign milik sendiri.',
            ], 403);
        }
        // PJ Bagian hanya boleh proses pengajuan dari departemen yang diawasi
        $deptIds = $user->getPjDepartmentIds();
        if (!in_array($resignation->employee?->department_id, $deptIds)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda hanya dapat memproses pengajuan dari departemen yang Anda awasi.',
            ], 403);
        }

        // Cegah pemrosesan ulang data yang sudah disetujui/ditolak di tingkat final atau PJ Bagian
        if ($resignation->status !== 'pending' || $resignation->pj_status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan ini sudah diproses sebelumnya.',
            ], 422);
        }

        if ($status === 'approved') {
            $resignation->update([
                'pj_status'      => 'approved',
                'pj_reviewed_by' => $user->id,
                'pj_reviewed_at' => now(),
                'pj_note'        => $pjNote,
            ]);

            // Kirim notifikasi ke Admin
            $admins = User::whereIn('role', ['admin', 'super_admin'])->get();
            foreach ($admins as $admin) {
                Notification::create([
                    'user_id' => $admin->id,
                    'title'   => 'Pengajuan Resign Di-ACC PJ Bagian',
                    'body'    => "Pengajuan pengunduran diri " . ($resignation->employee?->user?->name) . " telah di-ACC oleh PJ Bagian (" . $user->name . "). Menunggu persetujuan final Anda.",
                    'type'    => 'resignation',
                    'data'    => ['resignation_id' => $resignation->id],
                ]);
            }
        } else {
            // Jika ditolak oleh PJ Bagian, status utama juga langsung ditolak secara final
            $resignation->update([
                'pj_status'      => 'rejected',
                'pj_reviewed_by' => $user->id,
                'pj_reviewed_at' => now(),
                'pj_note'        => $pjNote,
                'status'         => 'rejected',
                'reviewed_by'    => $user->id,
                'reviewed_at'    => now(),
                'admin_note'     => $pjNote ?? 'Ditolak oleh PJ Bagian',
            ]);

            // Kirim notifikasi ke pegawai
            Notification::create([
                'user_id' => $resignation->employee->user_id,
                'title'   => 'Pengajuan Resign Ditolak PJ Bagian ❌',
                'body'    => 'Pengajuan pengunduran diri Anda telah ditolak oleh PJ Bagian. Catatan: ' . ($pjNote ?? '-'),
                'type'    => 'resignation',
                'data'    => ['resignation_id' => $resignation->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan pengunduran diri berhasil diproses oleh PJ Bagian.',
            'data'    => $resignation->load(['employee.user', 'employee.department', 'reviewer', 'pjReviewer']),
        ]);
    }

    /**
     * Mencatat pengunduran diri karyawan secara langsung oleh Admin / Super Admin.
     * Record langsung berstatus 'approved' tanpa perlu melalui alur pengajuan pegawai / PJ Bagian.
     */
    public function adminRecord(Request $request)
    {
        $admin = $request->user();
        if (!$admin->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Fitur ini khusus Administrator/HRD/Super Admin.'], 403);
        }

        $validated = $request->validate([
            'employee_id'    => 'required|exists:employees,id',
            'effective_date' => 'required|date',
            'reason'         => 'required|string|min:10|max:2000',
            'director_type'  => 'required|in:pt_director,rs_director',
            'attachment'     => 'nullable|file|mimes:pdf|max:5120',
        ]);

        $employee = Employee::with(['user', 'department', 'position'])->find($validated['employee_id']);
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan.'], 404);
        }

        // Cek apakah karyawan sudah memiliki pengajuan aktif
        $activePending = ResignationRequest::where('employee_id', $employee->id)
            ->whereIn('status', ['pending', 'approved'])
            ->first();

        if ($activePending) {
            return response()->json([
                'success' => false,
                'message' => 'Karyawan ini sudah memiliki pengajuan pengunduran diri yang sedang aktif atau sudah disetujui.',
            ], 422);
        }

        $requestDate   = Carbon::today();
        $effectiveDate = Carbon::parse($validated['effective_date'])->startOfDay();
        $noticeDays    = max(0, (int) $requestDate->diffInDays($effectiveDate, false));

        // Unggah dokumen pendukung jika ada
        $attachmentUrl = null;
        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');
            $fileName = 'resignation_admin_' . $employee->id . '_' . time() . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs('resignation-documents', $fileName, 'public');
            $attachmentUrl = '/storage/' . $path;
        }

        $resignation = ResignationRequest::create([
            'employee_id'    => $employee->id,
            'request_date'   => $requestDate->format('Y-m-d'),
            'effective_date' => $effectiveDate->format('Y-m-d'),
            'notice_days'    => $noticeDays,
            'reason'         => $validated['reason'],
            'attachment_url' => $attachmentUrl,
            'posisi'         => $employee->position?->name ?? 'Staf',
            'unit_kerja'     => $employee->department?->name ?? 'RSU Cempaka Lima',
            // Langsung approved — dicatat langsung oleh admin
            'status'         => 'approved',
            'reviewed_by'    => $admin->id,
            'reviewed_at'    => now(),
            'admin_note'     => 'Dicatat langsung oleh Administrator (' . $admin->name . ')',
            'pj_status'      => 'approved',
            'pj_reviewed_by' => $admin->id,
            'pj_reviewed_at' => now(),
            'pj_note'        => 'Dicatat langsung oleh Administrator — bypass alur PJ Bagian',
            // Kolom baru
            'recorded_by'    => $admin->id,
            'director_type'  => $validated['director_type'],
        ]);

        // Jika tanggal efektif sudah tiba/lewat saat dicatat langsung oleh Admin, nonaktifkan akun otomatis
        if ($resignation->isDeactivationDue()) {
            $resignation->deactivateEmployeeAccount();
        }

        // Notifikasi ke karyawan yang bersangkutan
        if ($employee->user) {
            $directorLabel = $validated['director_type'] === 'rs_director'
                ? 'Direktur RS Cempaka Lima (dr. Meri Lidiawati, MM, MKM, CHLQM)'
                : 'Direktur PT Cempaka Lima (Amir Hidayat, ST, MKM)';

            Notification::create([
                'user_id' => $employee->user->id,
                'title'   => 'Pengunduran Diri Anda Telah Dicatat',
                'body'    => "Pengunduran diri Anda (efektif per " . $effectiveDate->format('d/m/Y') . ") telah dicatat oleh Administrator. Surat ditandatangani oleh {$directorLabel}.",
                'type'    => 'resignation',
                'data'    => ['resignation_id' => $resignation->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengunduran diri karyawan berhasil dicatat.',
            'data'    => $resignation->load(['employee.user', 'employee.department', 'reviewer', 'pjReviewer', 'recordedBy']),
        ], 201);
    }

    /**
     * Memperbarui tanggal pengajuan dan/atau tanggal efektif pengunduran diri oleh Admin / Super Admin
     * (misalnya bila pegawai salah menginput tanggal saat mengajukan).
     */
    public function updateDates(Request $request, $id)
    {
        $admin = $request->user();
        if (!$admin->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Fitur ini khusus Admin atau Super Admin.',
            ], 403);
        }

        $validated = $request->validate([
            'effective_date' => 'required|date',
            'request_date'   => 'nullable|date',
        ]);

        $resignation = ResignationRequest::with(['employee.user', 'employee.department'])->findOrFail($id);

        $oldEffectiveFormatted = $resignation->effective_date
            ? Carbon::parse($resignation->effective_date)->timezone('Asia/Jakarta')->format('d/m/Y')
            : '-';

        $effectiveDate = Carbon::parse($validated['effective_date'], 'Asia/Jakarta')->startOfDay();
        $requestDate = !empty($validated['request_date'])
            ? Carbon::parse($validated['request_date'], 'Asia/Jakarta')->startOfDay()
            : ($resignation->request_date
                ? Carbon::parse($resignation->request_date, 'Asia/Jakarta')->startOfDay()
                : Carbon::today('Asia/Jakarta'));

        $noticeDays = max(0, (int) $requestDate->diffInDays($effectiveDate, false));

        $resignation->update([
            'request_date'   => $requestDate->format('Y-m-d'),
            'effective_date' => $effectiveDate->format('Y-m-d'),
            'notice_days'    => $noticeDays,
        ]);

        // Sinkronkan status aktif/nonaktif akun bila pengajuan sudah berstatus approved
        if ($resignation->status === 'approved' && $resignation->employee) {
            if ($resignation->isDeactivationDue()) {
                $resignation->deactivateEmployeeAccount();
            } elseif ($resignation->employee->status === 'inactive') {
                // Jika tanggal efektif digeser maju ke masa depan karena salah input sebelumnya,
                // aktifkan kembali status pegawai hingga tanggal efektif baru tiba.
                $resignation->employee->update(['status' => 'active']);
            }
        }

        if ($resignation->employee && $resignation->employee->user) {
            Notification::create([
                'user_id' => $resignation->employee->user->id,
                'title'   => 'Tanggal Pengunduran Diri Diperbarui',
                'body'    => "Admin ({$admin->name}) memperbarui tanggal efektif pengunduran diri Anda dari {$oldEffectiveFormatted} menjadi {$effectiveDate->format('d/m/Y')} (Notice: {$noticeDays} hari).",
                'type'    => 'resignation',
                'data'    => ['resignation_id' => $resignation->id],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Tanggal pengunduran diri berhasil diperbarui.',
            'data'    => $resignation->fresh()->load(['employee.user', 'employee.department', 'reviewer', 'pjReviewer', 'recordedBy']),
        ]);
    }

    /**
     * Menghapus pengajuan pengunduran diri oleh Admin / Super Admin.
     */

    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        if (!$user->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Fitur ini khusus Administrator/HRD/Super Admin.'], 403);
        }

        $resignation = ResignationRequest::findOrFail($id);

        if ($resignation->attachment_url) {
            $path = str_replace('/storage/', '', $resignation->attachment_url);
            Storage::disk('public')->delete($path);
        }

        $resignation->delete();

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan pengunduran diri berhasil dihapus oleh Admin.',
        ]);
    }

    /**
     * Menonaktifkan akun pegawai setelah resign disetujui.
     * Riwayat pegawai tetap disimpan, tetapi semua sesi login dicabut.
     */
    public function deactivateEmployeeAccount(Request $request, $id)
    {
        if (!$request->user()->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Hanya Admin/Super Admin yang dapat menonaktifkan akun pegawai.',
            ], 403);
        }

        $resignation = ResignationRequest::with(['employee.user'])->findOrFail($id);

        if ($resignation->status !== 'approved') {
            return response()->json([
                'success' => false,
                'message' => 'Akun hanya dapat dinonaktifkan setelah pengunduran diri disetujui HRD/Admin.',
            ], 422);
        }

        if (!$resignation->isDeactivationDue()) {
            $effectiveFormatted = $resignation->effective_date
                ? Carbon::parse($resignation->effective_date)->timezone('Asia/Jakarta')->translatedFormat('d F Y')
                : '-';
            return response()->json([
                'success' => false,
                'message' => "Akun belum dapat dinonaktifkan sebelum tanggal efektif berhenti ({$effectiveFormatted}). Akun tetap aktif selama masa notice dan akan nonaktif otomatis saat tanggal efektif tiba.",
            ], 422);
        }

        $employee = $resignation->employee;
        $targetUser = $employee?->user;

        if (!$employee || !$targetUser) {
            return response()->json([
                'success' => false,
                'message' => 'Data pegawai atau akun pengguna tidak ditemukan.',
            ], 404);
        }

        if ($targetUser->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Admin/Super Admin tidak dapat dinonaktifkan melalui pengajuan resign pegawai.',
            ], 422);
        }

        $resignation->deactivateEmployeeAccount();

        return response()->json([
            'success' => true,
            'message' => 'Akun pegawai berhasil dinonaktifkan. Seluruh sesi login telah dicabut.',
            'data' => [
                'employee_id' => $employee->id,
                'account_status' => 'inactive',
            ],
        ]);
    }
}

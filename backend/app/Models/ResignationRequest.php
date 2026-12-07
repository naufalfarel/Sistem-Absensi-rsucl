<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Model ResignationRequest
 * 
 * Merepresentasikan data pengajuan surat pengunduran diri (resignation) oleh karyawan.
 * Menyimpan tanggal pengajuan, tanggal efektif berhenti (wajib minimal 30 hari notice),
 * alasan pengunduran diri, berkas surat pendukung, serta status peninjauan oleh administrator.
 */
class ResignationRequest extends Model
{
    protected $fillable = [
        'employee_id',
        'request_date',
        'effective_date',
        'notice_days',
        'reason',
        'attachment_url',
        'posisi',
        'unit_kerja',
        'status',
        'reviewed_by',
        'reviewed_at',
        'admin_note',
        'pj_status',
        'pj_reviewed_by',
        'pj_reviewed_at',
        'pj_note',
        'recorded_by',
        'director_type',
    ];

    protected $casts = [
        'request_date'   => 'date',
        'effective_date' => 'date',
        'reviewed_at'    => 'datetime',
        'pj_reviewed_at' => 'datetime',
    ];

    /**
     * Relasi ke model Employee.
     */
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Relasi ke model User (sebagai Reviewer/Admin).
     */
    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Relasi ke model User (sebagai Reviewer/PJ Bagian).
     */
    public function pjReviewer()
    {
        return $this->belongsTo(User::class, 'pj_reviewed_by');
    }

    /**
     * Relasi ke model User (Admin/Super Admin yang mencatat resign secara langsung).
     */
    public function recordedBy()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * Accessor untuk menghitung sisa hari hingga tanggal efektif berhenti.
     */
    public function getDaysRemainingAttribute(): int
    {
        if (!$this->effective_date) return 0;
        $diff = now()->startOfDay()->diffInDays($this->effective_date->startOfDay(), false);
        return max(0, (int)$diff);
    }

    /**
     * Memeriksa apakah tanggal efektif pengunduran diri sudah tiba/terlewati (zona waktu WIB).
     */
    public function isDeactivationDue(?Carbon $asOfDate = null): bool
    {
        if (!$this->effective_date) {
            return false;
        }

        $todayStr = ($asOfDate ?? Carbon::today('Asia/Jakarta'))->toDateString();

        return $todayStr >= $this->effective_date->toDateString();
    }

    /**
     * Menonaktifkan akun pegawai yang terkait dengan pengajuan resign ini,
     * mencabut otoritas PJ Bagian bila ada, dan menghapus seluruh token login.
     */
    public function deactivateEmployeeAccount(): bool
    {
        $this->loadMissing(['employee.user']);
        $employee = $this->employee;
        $targetUser = $employee?->user;

        if ($this->status !== 'approved' || !$employee || !$targetUser || $targetUser->isAdmin()) {
            return false;
        }

        if ($employee->status === 'inactive') {
            return false;
        }

        DB::transaction(function () use ($employee, $targetUser) {
            $employee->update(['status' => 'inactive']);

            // Akun PJ yang resign tidak boleh tetap menjadi tujuan persetujuan unit.
            if ($targetUser->isPjBagian()) {
                $targetUser->pjDepartments()->detach();
                $targetUser->update([
                    'role' => 'employee',
                    'pj_bagian_department_id' => null,
                ]);
            }

            // Putuskan semua sesi web/mobile yang masih aktif.
            $targetUser->tokens()->delete();
        });

        return true;
    }

    /**
     * Menonaktifkan seluruh akun pegawai yang pengunduran dirinya sudah disetujui
     * dan telah memasuki atau melewati tanggal efektif berhenti.
     */
    public static function deactivateDueResignations(?int $employeeId = null, ?Carbon $asOfDate = null): int
    {
        $today = $asOfDate ?? Carbon::today('Asia/Jakarta');
        $todayStr = $today->toDateString();

        $dueResignations = static::with(['employee.user'])
            ->where('status', 'approved')
            ->whereDate('effective_date', '<=', $todayStr)
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->whereHas('employee', fn ($q) => $q->where('status', '!=', 'inactive'))
            ->get();

        $count = 0;
        foreach ($dueResignations as $resignation) {
            if ($resignation->isDeactivationDue($today) && $resignation->deactivateEmployeeAccount()) {
                $count++;
            }
        }

        return $count;
    }
}

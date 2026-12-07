<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Model AssignmentLetter
 * 
 * Merepresentasikan data surat tugas/undangan dinas luar karyawan.
 */
class AssignmentLetter extends Model
{
    protected $fillable = [
        'employee_id',
        'user_id',
        'source',
        'director_type',
        'letter_number',
        'letter_number_seq',
        'letter_date',
        'title',
        'issuing_institution',
        'purpose',
        'travel_purpose',
        'travel_date',
        'travel_time',
        'travel_place',
        'assigned_employees',
        'assigned_user_ids',
        'start_date',
        'end_date',
        'document_url',
        'attendance_proof_url',
        'activity_notes',
        'status',
        'admin_note',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'start_date'         => 'date:Y-m-d',
        'end_date'           => 'date:Y-m-d',
        'letter_date'        => 'date:Y-m-d',
        'reviewed_at'        => 'datetime',
        'assigned_employees' => 'array',
        'assigned_user_ids'  => 'array',
    ];

    /**
     * Relasi ke model Employee.
     */
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Relasi ke model User utama yang ditugaskan.
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Relasi ke model User (reviewer).
     */
    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Memeriksa apakah pengguna tertentu ditugaskan pada surat tugas ini
     * (melalui user_id, employee_id, assigned_user_ids, atau daftar assigned_employees).
     */
    public function isAssignedToUser(User $user): bool
    {
        $userId = (int) $user->id;
        $employeeId = $user->employee ? (int) $user->employee->id : null;

        if ($this->user_id && (int) $this->user_id === $userId) {
            return true;
        }

        if ($employeeId && $this->employee_id && (int) $this->employee_id === $employeeId) {
            return true;
        }

        if (in_array($userId, array_map('intval', $this->assigned_user_ids ?? []), true)) {
            return true;
        }

        foreach ($this->assigned_employees ?? [] as $assigned) {
            if (!empty($assigned['user_id']) && (int) $assigned['user_id'] === $userId) {
                return true;
            }
            if ($employeeId && !empty($assigned['employee_id']) && (int) $assigned['employee_id'] === $employeeId) {
                return true;
            }
        }

        return false;
    }
}

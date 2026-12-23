<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceCorrection extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['photo_path', 'second_photo_path'];

    protected $appends = ['has_second_photo'];

    protected $casts = ['by_pj' => 'boolean', 'hr_at' => 'datetime'];

    public function getHasSecondPhotoAttribute(): bool
    {
        return filled($this->second_photo_path);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function hr()
    {
        return $this->belongsTo(User::class);
    }
}

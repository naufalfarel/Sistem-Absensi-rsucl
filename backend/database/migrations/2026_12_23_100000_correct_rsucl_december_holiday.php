<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Hanya koreksi entri bawaan lama yang belum terkait piket atau absensi.
        DB::table('holidays')
            ->whereDate('date', '2026-12-24')
            ->where('name', 'Cuti Bersama Hari Raya Natal')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('holiday_work_assignments')
                ->whereColumn('holiday_work_assignments.holiday_id', 'holidays.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('attendance')
                ->whereColumn('attendance.holiday_id', 'holidays.id'))
            ->delete();
    }

    public function down(): void
    {
        // Jangan menambahkan hari libur pada instalasi yang sejak awal hanya libur tanggal 25.
    }
};

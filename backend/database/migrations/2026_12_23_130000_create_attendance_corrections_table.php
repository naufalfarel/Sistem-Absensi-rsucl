<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('by_pj');
            $table->date('work_date');
            $table->foreignId('schedule_id')->nullable()->constrained()->nullOnDelete();
            $table->string('shift_name');
            $table->dateTime('shift_start');
            $table->dateTime('shift_end');
            $table->foreignId('attendance_id')->nullable()->constrained('attendance')->nullOnDelete();
            $table->time('original_in')->nullable();
            $table->time('original_out')->nullable();
            $table->string('original_status')->nullable();
            $table->time('requested_in');
            $table->time('requested_out');
            $table->time('approved_in')->nullable();
            $table->time('approved_out')->nullable();
            $table->string('reason', 500);
            $table->string('photo_path');
            $table->string('status', 24)->index();
            $table->foreignId('hr_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('hr_at')->nullable();
            $table->string('hr_note', 500)->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_corrections');
    }
};

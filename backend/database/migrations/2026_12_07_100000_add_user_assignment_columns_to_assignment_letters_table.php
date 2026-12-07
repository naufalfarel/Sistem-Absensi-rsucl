<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambah dukungan penugasan berdasarkan user_id (termasuk Admin / Super Admin)
     * serta daftar assigned_user_ids untuk multi-user assignment.
     */
    public function up(): void
    {
        if (!Schema::hasTable('assignment_letters')) {
            return;
        }

        Schema::table('assignment_letters', function (Blueprint $table) {
            if (!Schema::hasColumn('assignment_letters', 'user_id')) {
                $table->foreignId('user_id')->nullable()->after('employee_id')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('assignment_letters', 'assigned_user_ids')) {
                $table->json('assigned_user_ids')->nullable()->after('assigned_employees');
            }
        });

        // Izinkan employee_id bernilai null agar akun admin/super_admin tanpa profil pegawai tetap bisa ditugaskan
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            try {
                DB::statement('ALTER TABLE assignment_letters DROP FOREIGN KEY assignment_letters_employee_id_foreign');
            } catch (\Throwable $e) {
                // Abaikan jika constraint tidak ada atau berbeda nama
            }

            DB::statement('ALTER TABLE assignment_letters MODIFY employee_id BIGINT UNSIGNED NULL');

            try {
                DB::statement('ALTER TABLE assignment_letters ADD CONSTRAINT assignment_letters_employee_id_foreign FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL');
            } catch (\Throwable $e) {
                // Abaikan jika constraint sudah ada
            }
        } else {
            Schema::table('assignment_letters', function (Blueprint $table) {
                $table->foreignId('employee_id')->nullable()->change();
                $table->string('document_url')->nullable()->change();
                $table->string('status', 50)->default('pending')->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('assignment_letters')) {
            return;
        }

        Schema::table('assignment_letters', function (Blueprint $table) {
            if (Schema::hasColumn('assignment_letters', 'assigned_user_ids')) {
                $table->dropColumn('assigned_user_ids');
            }
            if (Schema::hasColumn('assignment_letters', 'user_id')) {
                $table->dropConstrainedForeignId('user_id');
            }
        });
    }
};

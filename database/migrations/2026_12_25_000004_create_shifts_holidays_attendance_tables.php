<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_shifts', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('break_minutes')->default(60);
            $table->unsignedSmallInteger('late_grace_minutes')->default(15);
            $table->unsignedSmallInteger('early_leave_grace_minutes')->default(15);
            $table->boolean('is_overnight')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('public_holidays', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->date('holiday_date');
            $table->string('name', 150);
            // Cabang dihapus → libur cabang ikut terhapus (bukan dipromosikan jadi libur nasional).
            $table->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->restrictOnDelete();
            $table->boolean('is_national')->default(true);
            $table->boolean('is_cuti_bersama')->default(false);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            // MariaDB menganggap NULL berbeda di unique index; kunci skop non-null (0 = nasional)
            // dipakai agar libur nasional (branch_id NULL) tetap unik per tanggal.
            $table->unsignedBigInteger('branch_scope_key')->virtualAs('COALESCE(branch_id, 0)');

            $table->unique(['holiday_date', 'branch_scope_key'], 'public_holidays_date_scope_unique');
        });

        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->restrictOnDelete();
            // Shift yang sudah dipakai absensi tidak boleh hilang diam-diam (lihat WorkShiftController::destroy).
            $table->foreignId('work_shift_id')->nullable()->constrained('work_shifts')->restrictOnDelete();
            $table->date('attendance_date');
            // dateTime, bukan timestamp: hindari batas Y2038 pada MariaDB strict (SQLSTATE[22007]).
            $table->dateTime('clock_in_at')->nullable();
            $table->dateTime('clock_out_at')->nullable();
            $table->string('status', 20);
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('early_leave_minutes')->default(0);
            $table->unsignedInteger('work_minutes')->default(0);
            $table->string('source', 20)->default('manual');
            $table->text('notes')->nullable();
            $table->boolean('is_locked_by_payroll')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'attendance_date']);
            $table->index(['branch_id', 'attendance_date']);
        });

        // Izin route HR attendance & ESS. Idempoten: aman bila PermissionSeeder/PR lain sudah menanam baris yang sama.
        $parent = Permission::updateOrCreate(['name' => 'hr_attendance'], [
            'display_name' => 'HR Attendance',
            'parent_id' => null,
        ]);

        foreach (['create', 'edit', 'delete', 'export'] as $action) {
            Permission::updateOrCreate(['name' => "hr_attendance.{$action}"], [
                'display_name' => ucfirst($action) . ' HR Attendance',
                'parent_id' => $parent->id,
            ]);
        }

        Permission::updateOrCreate(['name' => 'ess'], [
            'display_name' => 'Employee Self Service',
            'parent_id' => null,
        ]);
    }

    public function down(): void
    {
        // Hanya hapus izin yang dibuat migrasi ini dan belum dipakai pivot (jangan rusak akses PR lain).
        // Child dulu.
        Permission::query()
            ->whereIn('name', ['hr_attendance.export', 'hr_attendance.delete', 'hr_attendance.edit', 'hr_attendance.create'])
            ->whereDoesntHave('employees')
            ->delete();

        // Parent (hr_attendance) hanya dihapus bila tidak ada child tersisa.
        $parent = Permission::query()->where('name', 'hr_attendance')->first();
        if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            Permission::query()->whereKey($parent->id)->whereDoesntHave('employees')->delete();
        }

        Permission::query()->where('name', 'ess')->whereDoesntHave('employees')->delete();

        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('public_holidays');
        Schema::dropIfExists('work_shifts');
    }
};

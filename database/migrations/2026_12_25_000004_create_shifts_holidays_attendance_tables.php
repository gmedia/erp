<?php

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
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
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
            $table->foreignId('work_shift_id')->nullable()->constrained('work_shifts')->nullOnDelete();
            $table->date('attendance_date');
            $table->timestamp('clock_in_at')->nullable();
            $table->timestamp('clock_out_at')->nullable();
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
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('public_holidays');
        Schema::dropIfExists('work_shifts');
    }
};

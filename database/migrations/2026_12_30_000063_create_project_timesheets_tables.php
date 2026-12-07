<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Timesheet proyek mingguan (T4C-PR2, #1083): `project_timesheets` (header per karyawan per minggu)
 * dan `project_timesheet_entries` (jam kerja per proyek/tugas/tanggal dengan snapshot tarif).
 *
 * Izin `project_timesheet*` sudah dibuat oleh migrasi 000060, jadi tidak ditambahkan lagi di sini.
 * Tidak ada perubahan pada tabel HRM: absensi dan cuti hanya dibaca saat validasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_timesheets', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('timesheet_number', 50)->unique();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('week_start_date');
            $table->date('week_end_date');
            $table->enum('status', ['draft', 'submitted', 'approved', 'rejected'])->default('draft');
            $table->decimal('total_hours', 8, 2)->default(0);
            $table->decimal('total_billable_hours', 8, 2)->default(0);
            $table->decimal('total_cost_amount', 15, 2)->default(0);
            $table->decimal('total_billable_amount', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'week_start_date'], 'project_timesheets_employee_week_unique');
            $table->index(['company_id', 'branch_id', 'status']);
        });

        Schema::create('project_timesheet_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_timesheet_id')->constrained('project_timesheets')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('project_task_id')->nullable()->constrained('project_tasks')->nullOnDelete();
            $table->foreignId('attendance_record_id')->nullable()->constrained('attendance_records')->nullOnDelete();
            $table->date('work_date');
            $table->decimal('hours', 6, 2);
            $table->boolean('is_billable')->default(true);
            $table->decimal('hourly_cost_rate', 15, 2)->default(0);
            $table->decimal('hourly_bill_rate', 15, 2)->default(0);
            $table->decimal('cost_amount', 15, 2)->default(0);
            $table->decimal('billable_amount', 15, 2)->default(0);
            $table->foreignId('customer_invoice_id')->nullable()->constrained('customer_invoices')->nullOnDelete();
            $table->string('attendance_warning', 120)->nullable();
            $table->text('description')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'work_date'], 'pte_project_work_date_idx');
            $table->index(['project_id', 'is_billable', 'customer_invoice_id'], 'pte_project_billing_idx');
            $table->index(['work_date'], 'pte_work_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_timesheet_entries');
        Schema::dropIfExists('project_timesheets');
    }
};

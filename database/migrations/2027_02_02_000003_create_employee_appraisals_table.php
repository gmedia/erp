<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penilaian kinerja per karyawan per siklus (T6D-PR3, #1393).
 *
 * Status: draft -> submitted -> calibrated -> finalized (terminal). Data kinerja bersifat sensitif
 * (UU PDP): akses dibatasi karyawan terkait, atasan/reviewer, dan HR ber-izin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_appraisals', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('appraisal_cycle_id')->constrained('appraisal_cycles')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('reviewer_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->decimal('total_score', 8, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('calibrated_at')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();

            $table->unique(['appraisal_cycle_id', 'employee_id'], 'employee_appraisals_cycle_employee_unique');
            $table->index(['company_id', 'status'], 'employee_appraisals_company_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_appraisals');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll run, item, dan baris komponen (T3A-PR5a, #1055).
 *
 * - Seluruh timestamp memakai `dateTime` (bukan `timestamp`, hindari batas Y2038).
 * - Nominal `decimal(18,2)`; `pph21_amount` boleh negatif (lebih bayar Desember/terminasi).
 * - Snapshot identitas pajak/bank pada `payroll_items` disimpan dalam bentuk masked (UU PDP) dan
 *   dipertahankan sesuai kewajiban penyimpanan 10 tahun UU KUP; item tidak dihapus bersama karyawan
 *   (`restrictOnDelete`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_runs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('document_number', 40)->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('companies')->restrictOnDelete();
            $table->smallInteger('period_year');
            $table->tinyInteger('period_month');
            $table->string('run_type', 20);
            $table->string('status', 24)->default('draft');
            $table->decimal('total_gross', 18, 2)->default(0);
            $table->decimal('total_tax_pph21', 18, 2)->default(0);
            $table->decimal('total_bpjs_employer', 18, 2)->default(0);
            $table->decimal('total_bpjs_employee', 18, 2)->default(0);
            $table->decimal('total_deductions', 18, 2)->default(0);
            $table->decimal('total_net_pay', 18, 2)->default(0);
            $table->unsignedInteger('employee_count')->default(0);
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('calculated_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['branch_id', 'period_year', 'period_month', 'run_type'], 'payroll_runs_period_unique');
            $table->index(['status', 'period_year', 'period_month']);
        });

        Schema::create('payroll_items', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('companies')->restrictOnDelete();

            // Snapshot identitas pajak & bank (masked), dasar bukti potong dan retensi 10 tahun.
            $table->string('ptkp_status', 10);
            $table->string('ter_category', 2)->nullable();
            $table->string('tax_calculation_method', 20);
            $table->string('npwp_masked', 32)->nullable();
            $table->string('nik_masked', 32)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_account_holder', 150)->nullable();
            $table->string('bank_account_last4', 4)->nullable();

            $table->decimal('base_salary', 18, 2)->default(0);
            $table->decimal('taxable_allowances', 18, 2)->default(0);
            $table->decimal('non_taxable_allowances', 18, 2)->default(0);
            $table->decimal('overtime_amount', 18, 2)->default(0);
            $table->decimal('thr_bonus_amount', 18, 2)->default(0);
            $table->decimal('gross_income', 18, 2)->default(0);
            $table->decimal('bpjs_jkk_employer', 18, 2)->default(0);
            $table->decimal('bpjs_jkm_employer', 18, 2)->default(0);
            $table->decimal('bpjs_jkn_employer', 18, 2)->default(0);
            $table->decimal('bpjs_jht_employer', 18, 2)->default(0);
            $table->decimal('bpjs_jp_employer', 18, 2)->default(0);
            $table->decimal('bpjs_jkn_employee', 18, 2)->default(0);
            $table->decimal('bpjs_jht_employee', 18, 2)->default(0);
            $table->decimal('bpjs_jp_employee', 18, 2)->default(0);
            // Boleh negatif: lebih bayar Desember / terminasi menambah net_pay.
            $table->decimal('pph21_amount', 18, 2)->default(0);
            $table->decimal('gross_up_allowance', 18, 2)->default(0);
            $table->decimal('other_deductions', 18, 2)->default(0);
            $table->decimal('net_pay', 18, 2)->default(0);

            $table->decimal('unpaid_leave_days', 6, 2)->default(0);
            $table->decimal('overtime_hours', 8, 2)->default(0);

            $table->foreignId('coretax_export_batch_id')->nullable()
                ->constrained('coretax_export_batches')->nullOnDelete();
            $table->string('coretax_export_status', 20)->default('pending');

            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['payroll_run_id', 'employee_id'], 'payroll_items_run_employee_unique');
            $table->index(['employee_id', 'payroll_run_id']);
            $table->index('branch_id');
        });

        Schema::create('payroll_item_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payroll_item_id')->constrained('payroll_items')->cascadeOnDelete();
            $table->foreignId('payroll_component_id')->nullable()
                ->constrained('payroll_components')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 120);
            $table->string('category', 20);
            $table->boolean('is_taxable')->default(false);
            $table->decimal('amount', 18, 2)->default(0);
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->index(['payroll_item_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_item_lines');
        Schema::dropIfExists('payroll_items');
        Schema::dropIfExists('payroll_runs');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skema Akuntansi Sewa PSAK 73 / IFRS 16 (T9A-PR6, #1675).
 *
 * Tiga tabel: kontrak sewa, jadwal amortisasi per periode, dan pivot jurnal
 * multi-book (tanpa FK jurnal tunggal di `lease_schedules`). Seluruh FK
 * finansial/tenant memakai restrictOnDelete; hanya `created_by` opsional yang
 * memakai nullOnDelete, sedangkan anak jadwal memakai cascadeOnDelete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_contracts', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('contract_number', 60);
            $table->foreignId('lessor_supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->string('asset_description', 255);
            $table->string('currency_code', 10)->default('IDR');
            $table->decimal('exchange_rate', 18, 6)->default('1.000000');
            $table->date('commencement_date');
            $table->date('end_date');
            $table->unsignedInteger('term_months');
            $table->string('payment_timing', 16)->default('arrears');
            $table->decimal('monthly_payment_amount', 15, 2);
            $table->decimal('annual_ibr_percent', 8, 4);
            $table->decimal('initial_direct_cost', 15, 2)->default('0.00');
            $table->decimal('restoration_provision', 15, 2)->default('0.00');
            $table->decimal('residual_guarantee', 15, 2)->default('0.00');
            $table->boolean('is_short_term_exempt')->default(false);
            $table->boolean('is_low_value_exempt')->default(false);
            $table->string('tax_book_treatment', 32)->default('operating_straight_line');
            $table->decimal('initial_liability_amount', 15, 2)->default('0.00');
            $table->decimal('initial_rou_amount', 15, 2)->default('0.00');
            $table->decimal('initial_liability_functional', 15, 2)->default('0.00');
            $table->decimal('initial_rou_functional', 15, 2)->default('0.00');
            $table->foreignId('rou_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('accum_depr_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('liability_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('interest_expense_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('depreciation_expense_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('rent_clearing_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('restoration_provision_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('fiscal_rent_expense_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->string('status', 24)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'contract_number'], 'lease_contracts_company_number_unique');
        });

        Schema::create('lease_schedules', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('lease_contract_id')->constrained('lease_contracts')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->unsignedInteger('contract_version')->default(1);
            $table->unsignedInteger('period_number');
            $table->date('due_date');
            $table->decimal('opening_liability', 15, 2);
            $table->decimal('payment_amount', 15, 2);
            $table->decimal('interest_amount', 15, 2);
            $table->decimal('principal_reduction', 15, 2);
            $table->decimal('closing_liability', 15, 2);
            $table->decimal('rou_depreciation_amount', 15, 2);
            $table->decimal('closing_rou_nbv', 15, 2);
            $table->decimal('payment_functional', 15, 2);
            $table->decimal('interest_functional', 15, 2);
            $table->decimal('principal_functional', 15, 2);
            $table->decimal('rou_depreciation_functional', 15, 2);
            $table->decimal('closing_rou_nbv_functional', 15, 2);
            $table->string('status', 24)->default('scheduled');
            $table->timestamps();

            $table->index(['lease_contract_id', 'status', 'period_number'], 'lease_sched_contract_status_period_idx');
        });

        Schema::create('lease_schedule_journals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lease_schedule_id')->nullable()->constrained('lease_schedules')->cascadeOnDelete();
            $table->foreignId('lease_contract_id')->constrained('lease_contracts')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->string('book_code', 24)->default('STATUTORY');
            $table->string('posting_stage', 32);
            $table->timestamps();

            $table->unique(
                ['lease_contract_id', 'lease_schedule_id', 'book_code', 'posting_stage'],
                'lease_sched_journals_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_schedule_journals');
        Schema::dropIfExists('lease_schedules');
        Schema::dropIfExists('lease_contracts');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mesin konsolidasi grup (T4D-PR5, #1098).
 *
 * `consolidation_runs` menyimpan satu eksekusi konsolidasi beserta snapshot kurs IMUTABEL
 * (`rate_snapshots`, PSAK 10) dan snapshot laporan (`report_snapshot_json`) agar run historis tidak
 * pernah berubah walau `exchange_rates` diubah kemudian. `consolidation_eliminations` menyimpan baris
 * eliminasi otomatis (antar perusahaan) dan manual per run. FK ke master dan perusahaan sumber/target memakai restrictOnDelete;
 * FK audit ke pengguna nullOnDelete; baris eliminasi ikut terhapus bersama run (cascade).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('consolidation_runs')) {
            Schema::create('consolidation_runs', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->string('run_number', 50)->unique();
                $table->foreignId('parent_company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
                $table->date('as_of_date');
                $table->foreignId('reporting_currency_id')->constrained('currencies')->restrictOnDelete();
                $table->enum('status', ['draft', 'completed', 'locked'])->default('completed');
                $table->json('rate_snapshots');
                $table->json('summary_json')->nullable();
                $table->longText('report_snapshot_json')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'cons_run_created_by_fk')->nullOnDelete();
                $table->foreignId('locked_by')->nullable()->constrained('users', 'id', 'cons_run_locked_by_fk')->nullOnDelete();
                $table->dateTime('locked_at')->nullable();
                $table->timestamps();

                $table->unique(['parent_company_id', 'fiscal_year_id', 'as_of_date', 'reporting_currency_id'], 'consolidation_run_scope_unique');
            });
        }

        if (! Schema::hasTable('consolidation_eliminations')) {
            Schema::create('consolidation_eliminations', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('consolidation_run_id')->constrained('consolidation_runs', 'id', 'cons_elim_run_fk')->cascadeOnDelete();
                $table->enum('elimination_type', [
                    'auto_ic_balance',
                    'auto_ic_pnl',
                    'manual_unrealized_profit',
                    'manual_investment_equity',
                    'manual_other',
                ]);
                $table->foreignId('source_company_id')->nullable()->constrained('companies', 'id', 'cons_elim_source_company_fk')->restrictOnDelete();
                $table->foreignId('target_company_id')->nullable()->constrained('companies', 'id', 'cons_elim_target_company_fk')->restrictOnDelete();
                $table->string('debit_account_code', 30);
                $table->string('credit_account_code', 30);
                $table->decimal('amount', 15, 2);
                $table->text('description')->nullable();
                $table->boolean('is_automatic')->default(false);
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'cons_elim_created_by_fk')->nullOnDelete();
                $table->timestamps();

                $table->index(['consolidation_run_id', 'is_automatic'], 'cons_elim_run_auto_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            Schema::dropIfExists('consolidation_eliminations');
            Schema::dropIfExists('consolidation_runs');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
};

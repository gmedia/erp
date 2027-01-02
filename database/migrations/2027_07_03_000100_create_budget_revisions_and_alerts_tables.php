<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Budget Control Phase 2 (#2357): revisi anggaran beraudit dan peringatan ambang 80/90/100%.
 *
 * Aditif dan aman untuk rolling upgrade: `budgets.revision_number` diberi default 0 dan setiap
 * tabel baru memakai `ulid` publik. Seluruh FK finansial/tenant memakai restrictOnDelete; hanya
 * baris anak milik revisi yang memakai cascadeOnDelete.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('budgets', 'revision_number')) {
            Schema::table('budgets', function (Blueprint $table): void {
                $table->unsignedInteger('revision_number')->default(0)->after('status');
            });
        }

        if (! Schema::hasTable('budget_revisions')) {
            Schema::create('budget_revisions', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->foreignId('budget_id')->constrained('budgets')->restrictOnDelete();
                $table->unsignedInteger('revision_number');
                $table->text('reason');
                $table->string('status', 16)->default('draft');
                $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_notes')->nullable();
                $table->decimal('previous_total_amount', 18, 2);
                $table->decimal('new_total_amount', 18, 2);
                $table->timestamps();

                $table->unique(['budget_id', 'revision_number'], 'budget_revisions_budget_revision_unique');
                $table->index(['company_id', 'status'], 'budget_revisions_company_status_idx');
                $table->index('branch_id');
                $table->index('requested_by');
                $table->index('reviewed_by');
            });
        }

        if (! Schema::hasTable('budget_revision_lines')) {
            Schema::create('budget_revision_lines', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('budget_revision_id')
                    ->constrained('budget_revisions', 'id', 'budget_revision_lines_revision_fk')
                    ->cascadeOnDelete();
                $table->foreignId('budget_line_id')
                    ->nullable()
                    ->constrained('budget_lines', 'id', 'budget_revision_lines_line_fk')
                    ->restrictOnDelete();
                $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
                $table->decimal('previous_amount', 18, 2);
                $table->decimal('new_amount', 18, 2);
                $table->decimal('delta_amount', 18, 2);
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->index(['budget_revision_id', 'account_id'], 'budget_revision_lines_revision_account_idx');
                $table->index('budget_line_id');
            });
        }

        if (! Schema::hasTable('budget_threshold_alerts')) {
            Schema::create('budget_threshold_alerts', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->foreignId('budget_id')->constrained('budgets')->restrictOnDelete();
                $table->foreignId('budget_line_id')
                    ->nullable()
                    ->constrained('budget_lines', 'id', 'budget_threshold_alerts_line_fk')
                    ->restrictOnDelete();
                $table->unsignedTinyInteger('threshold_percent');
                $table->string('period_key', 32);
                $table->string('idempotency_key', 191)->unique();
                $table->decimal('budget_amount', 18, 2);
                $table->decimal('actual_amount', 18, 2);
                $table->decimal('committed_amount', 18, 2);
                $table->decimal('utilization_percent', 8, 2);
                $table->string('status', 16)->default('open');
                $table->timestamp('triggered_at');
                $table->foreignId('acknowledged_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('acknowledged_at')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'status', 'threshold_percent'], 'budget_threshold_alerts_company_status_idx');
                $table->index(['budget_id', 'period_key'], 'budget_threshold_alerts_budget_period_idx');
                $table->index('branch_id');
                $table->index('budget_line_id');
                $table->index('acknowledged_by');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_threshold_alerts');
        Schema::dropIfExists('budget_revision_lines');
        Schema::dropIfExists('budget_revisions');

        if (Schema::hasColumn('budgets', 'revision_number')) {
            Schema::table('budgets', function (Blueprint $table): void {
                $table->dropColumn('revision_number');
            });
        }
    }
};

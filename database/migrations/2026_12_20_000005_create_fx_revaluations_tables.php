<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revaluasi kurs periode-akhir (T2A-PR5, #1031).
 *
 * - `fx_revaluations`: header revaluasi (draft -> posted -> reversed). `branch_id` null = seluruh cabang.
 * - `fx_revaluation_lines`: snapshot per item moneter valas terbuka (AR invoice / AP bill).
 *
 * Idempoten lewat guard Schema::hasTable. Tidak menanam baris document_sequences.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fx_revaluations')) {
            Schema::create('fx_revaluations', function (Blueprint $table) {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->string('revaluation_number', 50)->unique();
                $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('fiscal_year_id')->nullable()->constrained('fiscal_years')->nullOnDelete();
                $table->date('revaluation_date');
                $table->date('reverse_date')->nullable();
                $table->boolean('auto_reverse')->default(false);
                $table->string('status', 20)->default('draft');
                $table->decimal('total_unrealized_gain', 18, 2)->default(0);
                $table->decimal('total_unrealized_loss', 18, 2)->default(0);
                $table->decimal('net_unrealized_fx', 18, 2)->default(0);
                $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('posted_at')->nullable();
                $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->timestamps();

                $table->index(['branch_id', 'revaluation_date']);
                $table->index(['status', 'reverse_date']);
            });
        }

        if (! Schema::hasTable('fx_revaluation_lines')) {
            Schema::create('fx_revaluation_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fx_revaluation_id')->constrained('fx_revaluations')->cascadeOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('source_type', 20);
                $table->unsignedBigInteger('source_id');
                $table->string('document_number', 64);
                $table->string('partner_name', 255)->nullable();
                $table->char('currency', 3);
                $table->decimal('open_foreign_amount', 18, 2);
                $table->decimal('historical_rate', 18, 6);
                $table->decimal('closing_rate', 18, 6);
                $table->decimal('historical_base_amount', 18, 2);
                $table->decimal('revalued_base_amount', 18, 2);
                $table->decimal('unrealized_fx_gain_loss', 18, 2);
                $table->timestamps();

                $table->index(['source_type', 'source_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fx_revaluation_lines');
        Schema::dropIfExists('fx_revaluations');
    }
};

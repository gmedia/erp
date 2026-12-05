<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rincian pajak per dokumen & baris (#967, T1A-PR3, blueprint §3.2-C).
 * Nilai di sini adalah snapshot hasil kalkulasi saat dokumen disinkronkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_document_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->morphs('taxable');
            $table->nullableMorphs('taxable_item');
            $table->foreignId('tax_rule_id')->constrained('tax_rules')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('tax_type', 32);
            $table->boolean('is_withholding')->default(false);
            $table->boolean('is_creditable')->default(true);
            $table->decimal('base_amount', 18, 2);
            $table->decimal('dpp_multiplier_snapshot', 12, 8)->default(1.00000000);
            $table->decimal('dpp_amount', 18, 2);
            $table->decimal('rate_percent_snapshot', 8, 4);
            $table->decimal('tax_amount', 18, 2);
            $table->string('transaction_currency', 3)->default('IDR');
            $table->decimal('tax_exchange_rate', 18, 6)->default(1.000000);
            $table->decimal('dpp_idr', 18, 2);
            $table->decimal('tax_amount_idr', 18, 2);
            $table->timestamps();

            $table->index(['taxable_type', 'taxable_id'], 'tdl_taxable_idx');
            $table->index(['branch_id', 'tax_type'], 'tdl_branch_type_idx');
            $table->index(['tax_rule_id'], 'tdl_tax_rule_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_document_lines');
    }
};

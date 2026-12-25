<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uang muka pelanggan sebagai liabilitas kontrak, PSAK 115 (#2096).
 *
 * `amount` adalah nilai bersih sebelum PPN; `total_amount` = `amount` + `tax_amount` = kas yang diterima. Kolom snapshot
 * pajak kosong bila tidak ada grup pajak. Sisa uang muka dihitung (`total_amount` - `applied_amount`), tidak disimpan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_down_payments', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('dp_number')->nullable()->unique();
            $table->date('dp_date');
            $table->string('payment_method', 20)->default('bank_transfer');
            $table->foreignId('bank_account_id')->constrained('accounts')->restrictOnDelete();
            $table->char('currency', 3)->default('IDR');
            $table->decimal('exchange_rate', 18, 6)->default(1);
            $table->decimal('amount', 15, 2);
            $table->foreignId('tax_group_id')->nullable()->constrained('tax_groups')->restrictOnDelete();
            $table->foreignId('tax_rule_id')->nullable()->constrained('tax_rules')->restrictOnDelete();
            $table->decimal('rate_percent_snapshot', 8, 4)->nullable();
            $table->decimal('dpp_multiplier_snapshot', 12, 8)->nullable();
            $table->decimal('dpp_amount', 15, 2)->nullable();
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('tax_exchange_rate', 18, 6)->nullable();
            $table->decimal('tax_amount_idr', 18, 2)->nullable();
            $table->decimal('total_amount', 15, 2);
            $table->decimal('base_amount', 18, 2);
            $table->decimal('applied_amount', 15, 2)->default(0);
            $table->string('status', 20)->default('draft');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status', 'dp_date'], 'cust_dp_company_status_date_idx');
            $table->index(['company_id', 'customer_id', 'status'], 'cust_dp_company_customer_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_down_payments');
    }
};

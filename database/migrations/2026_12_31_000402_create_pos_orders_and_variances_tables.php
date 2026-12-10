<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pesanan, item, pembayaran, dan varians stok POS native (T6C-POS-PR2, #1246). Seluruh FK bisnis,
 * fiskal/GL, pajak, dan payment intent memakai RESTRICT agar rekaman audit 10 tahun (UU KUP) tidak
 * ter-orphan; hanya item pesanan yang cascade dari pesanan induk. Kolom waktu domain memakai DATETIME
 * (bukan TIMESTAMP, aman dari batas tahun 2038). Pengali DPP memakai DECIMAL(12,8) agar 11/12 presisi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_orders', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('pos_terminal_id')->constrained('pos_terminals')->restrictOnDelete();
            $table->foreignId('pos_shift_id')->constrained('pos_shifts')->restrictOnDelete();
            $table->string('order_number', 64);
            $table->string('client_ref_id', 100)->nullable();
            $table->string('client_idempotency_key', 100);
            $table->foreignId('cashier_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->string('tax_treatment', 32)->default('digunggung');
            $table->string('counterparty_name', 191)->nullable();
            $table->string('counterparty_npwp_16', 20)->nullable();
            $table->string('counterparty_nik', 20)->nullable();
            $table->string('counterparty_nitku_22', 30)->nullable();
            $table->text('counterparty_address')->nullable();
            $table->dateTime('transacted_at');
            $table->date('effective_posting_date');
            $table->unsignedSmallInteger('tax_period_year');
            $table->unsignedTinyInteger('tax_period_month');
            $table->string('tax_status', 32)->default('ready');
            $table->char('currency', 3)->default('IDR');
            $table->decimal('subtotal', 18, 2)->default(0);
            $table->decimal('discount_amount', 18, 2)->default(0);
            $table->decimal('dpp_amount', 18, 2)->default(0);
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->decimal('rounding_amount', 18, 2)->default(0);
            $table->decimal('grand_total', 18, 2)->default(0);
            $table->decimal('paid_total', 18, 2)->default(0);
            $table->decimal('change_amount', 18, 2)->default(0);
            $table->decimal('cogs_total', 18, 2)->default(0);
            $table->string('status', 32)->default('completed');
            $table->string('stock_reconciliation_status', 32)->default('allocated');
            $table->foreignId('tax_invoice_id')->nullable()->constrained('tax_invoices')->restrictOnDelete();
            $table->foreignId('coretax_export_batch_id')->nullable()->constrained('coretax_export_batches')->restrictOnDelete();
            $table->foreignId('sales_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('cogs_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'order_number'], 'pos_orders_company_number_uniq');
            $table->unique(['company_id', 'client_idempotency_key'], 'pos_orders_company_idempotency_uniq');
            $table->index(['company_id', 'branch_id', 'status'], 'pos_orders_company_branch_status_idx');
            $table->index(['company_id', 'tax_period_year', 'tax_period_month', 'tax_treatment', 'tax_status'], 'pos_orders_company_tax_period_idx');
        });

        Schema::create('pos_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_order_id')->constrained('pos_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->decimal('quantity', 15, 2);
            $table->decimal('allocated_quantity', 15, 2)->default(0);
            $table->decimal('shortage_quantity', 15, 2)->default(0);
            $table->decimal('unit_price', 18, 2);
            $table->decimal('discount_amount', 18, 2)->default(0);
            $table->foreignId('tax_rule_id')->nullable()->constrained('tax_rules')->restrictOnDelete();
            $table->decimal('dpp_multiplier_snapshot', 12, 8)->nullable();
            $table->decimal('dpp_amount', 18, 2)->default(0);
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->decimal('line_total', 18, 2);
            $table->decimal('unit_cost_snapshot', 18, 2)->default(0);
            $table->json('scanned_serial_numbers')->nullable();
            $table->string('lot_reconciliation_status', 32)->default('not_applicable');
            $table->timestamps();
        });

        Schema::create('pos_payments', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('pos_order_id')->constrained('pos_orders')->restrictOnDelete();
            $table->string('payment_method', 32);
            $table->decimal('amount', 18, 2);
            $table->decimal('mdr_fee_amount', 18, 2)->default(0);
            $table->decimal('net_amount', 18, 2);
            $table->foreignId('target_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('payment_intent_id')->nullable()->constrained('payment_intents')->restrictOnDelete();
            $table->string('external_reference', 191)->nullable();
            $table->string('proof_status', 24)->default('not_required');
            $table->string('proof_upload_path', 255)->nullable();
            $table->dateTime('paid_at');
            $table->timestamps();

            $table->index(['company_id', 'pos_order_id', 'payment_method'], 'pos_payments_company_order_method_idx');
        });

        Schema::create('pos_stock_variances', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('pos_order_id')->constrained('pos_orders')->restrictOnDelete();
            $table->foreignId('pos_order_item_id')->constrained('pos_order_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('tracking_mode', 24)->default('none');
            $table->decimal('shortage_quantity', 15, 2);
            $table->decimal('provisional_unit_cost', 18, 2);
            $table->decimal('provisional_cogs_amount', 18, 2);
            $table->string('status', 40)->default('pending_review');
            $table->foreignId('resolution_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'status'], 'pos_stock_variances_company_branch_status_idx');
        });

        Schema::table('payment_intents', function (Blueprint $table) {
            $table->foreignId('pos_order_id')->nullable()->after('customer_subscription_id')
                ->constrained('pos_orders')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_intents', 'pos_order_id')) {
            Schema::table('payment_intents', function (Blueprint $table) {
                $table->dropConstrainedForeignId('pos_order_id');
            });
        }

        Schema::dropIfExists('pos_stock_variances');
        Schema::dropIfExists('pos_payments');
        Schema::dropIfExists('pos_order_items');
        Schema::dropIfExists('pos_orders');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refund POS native ber-SoD (T6C-POS-PR3, #1250). `approved_by_user_id` NOT NULL: penyetuju wajib
 * berbeda dari pembuat (divalidasi di lapisan aksi). Semua FK RESTRICT, termasuk referensi opsional
 * jurnal/nota retur/batch CoreTax agar jejak fiskal/GL tidak bisa dihapus. Waktu domain memakai
 * DATETIME (aman dari batas tahun 2038).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_refunds', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('pos_order_id')->constrained('pos_orders')->restrictOnDelete();
            $table->foreignId('pos_shift_id')->constrained('pos_shifts')->restrictOnDelete();
            $table->string('refund_number', 64);
            $table->string('client_idempotency_key', 100);
            $table->string('refund_mode', 32);
            $table->dateTime('refunded_at');
            $table->date('effective_posting_date');
            $table->unsignedSmallInteger('tax_period_year');
            $table->unsignedTinyInteger('tax_period_month');
            $table->decimal('dpp_amount', 18, 2)->default(0);
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->decimal('grand_total', 18, 2);
            $table->foreignId('coretax_export_batch_id')->nullable()->constrained('coretax_export_batches')->restrictOnDelete();
            $table->foreignId('nota_retur_tax_invoice_id')->nullable()->constrained('tax_invoices')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 255);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'refund_number'], 'pos_refunds_company_number_uniq');
            $table->unique(['company_id', 'client_idempotency_key'], 'pos_refunds_company_idempotency_uniq');
            $table->index(['company_id', 'pos_order_id'], 'pos_refunds_company_order_idx');
            $table->index(['company_id', 'tax_period_year', 'tax_period_month'], 'pos_refunds_company_tax_period_idx');
        });

        Schema::create('pos_refund_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_refund_id')->constrained('pos_refunds')->cascadeOnDelete();
            $table->foreignId('pos_order_item_id')->constrained('pos_order_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 15, 2);
            $table->decimal('dpp_amount', 18, 2)->default(0);
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->decimal('line_total', 18, 2);
            $table->json('returned_lot_allocations')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_refund_items');
        Schema::dropIfExists('pos_refunds');
    }
};

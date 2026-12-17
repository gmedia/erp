<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi 3-way match PO-GR-Bill (T8A-PR1, #1635).
 *
 * - Melengkapi kolom FX `goods_receipts` (currency/exchange_rate) bila belum ada; pada instalasi
 *   standar kolom ini sudah dibuat migrasi FX T2A-PR3 sehingga langkah ini idempoten.
 * - `three_way_match_policies`: satu kebijakan toleransi aktif per perusahaan.
 * - `supplier_bill_match_exceptions`: baris selisih 3-way match per item tagihan, memakai ULID publik
 *   dan FK `restrictOnDelete()` untuk relasi tenant/dokumen (zero-rework guard #1128).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->ensureGoodsReceiptFxColumns();

        if (! Schema::hasTable('three_way_match_policies')) {
            Schema::create('three_way_match_policies', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->decimal('qty_tolerance_percent', 8, 4)->default('0.0000');
                $table->decimal('price_tolerance_percent', 8, 4)->default('1.0000');
                $table->decimal('amount_tolerance_base', 18, 4)->default('10000.0000');
                $table->string('action_on_variance', 32)->default('hold_for_approval');
                $table->boolean('require_gr_for_stockable_items')->default(true);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique('company_id', 'three_way_match_policies_company_unique');
            });
        }

        if (! Schema::hasTable('supplier_bill_match_exceptions')) {
            Schema::create('supplier_bill_match_exceptions', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('supplier_bill_id')->constrained('supplier_bills')->cascadeOnDelete();
                $table->foreignId('supplier_bill_item_id')->nullable()->constrained('supplier_bill_items')->nullOnDelete();
                $table->foreignId('purchase_order_item_id')->nullable()->constrained('purchase_order_items')->restrictOnDelete();
                $table->foreignId('goods_receipt_item_id')->nullable()->constrained('goods_receipt_items')->restrictOnDelete();
                $table->string('exception_code', 40);
                $table->decimal('ordered_qty', 18, 4)->nullable();
                $table->decimal('net_received_qty', 18, 4)->nullable();
                $table->decimal('cumulative_billed_qty', 18, 4)->nullable();
                $table->decimal('po_unit_price', 18, 4)->nullable();
                $table->decimal('bill_net_unit_price', 18, 4)->nullable();
                $table->decimal('commercial_price_variance_base', 18, 4)->default('0.0000');
                $table->decimal('fx_rate_delta_base', 18, 4)->default('0.0000');
                $table->string('book_code', 24)->default('STATUTORY');
                $table->string('status', 24)->default('open');
                $table->text('override_reason')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'status'], 'sbme_company_status_idx');
                $table->index(['supplier_bill_id', 'status'], 'sbme_bill_status_idx');
                $table->index('supplier_bill_item_id', 'sbme_bill_item_idx');
                $table->index('purchase_order_item_id', 'sbme_po_item_idx');
                $table->index('goods_receipt_item_id', 'sbme_gr_item_idx');
                $table->index('exception_code', 'sbme_exception_code_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_bill_match_exceptions');
        Schema::dropIfExists('three_way_match_policies');
    }

    /**
     * Kolom FX `goods_receipts` sudah menjadi baseline migrasi T2A-PR3; tambahkan hanya bila
     * instalasi lama belum memilikinya.
     */
    private function ensureGoodsReceiptFxColumns(): void
    {
        if (! Schema::hasTable('goods_receipts')) {
            return;
        }

        $hasCurrency = Schema::hasColumn('goods_receipts', 'currency');
        $hasExchangeRate = Schema::hasColumn('goods_receipts', 'exchange_rate');

        if ($hasCurrency && $hasExchangeRate) {
            return;
        }

        Schema::table('goods_receipts', function (Blueprint $table) use ($hasCurrency, $hasExchangeRate): void {
            if (! $hasCurrency) {
                $table->string('currency', 10)->default('IDR');
            }

            if (! $hasExchangeRate) {
                $table->decimal('exchange_rate', 18, 6)->default('1.000000');
            }
        });
    }
};

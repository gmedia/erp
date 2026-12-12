<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Penerimaan barang jadi subkontrak (T6B-PR6, #1344).
 *
 * `goods_receipts` boleh berasal dari pesanan subkontrak, sehingga `purchase_order_id` menjadi
 * opsional dan ditambahkan `subcontract_order_id` + `subcontract_conversion_cost`. Baris item
 * mendapat `subcontract_order_item_id` (dan `purchase_order_item_id` menjadi opsional). Semua FK
 * domain RESTRICT: penghapusan master ditolak lewat guard 422, bukan 500.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->foreignId('purchase_order_id')->nullable()->change();
            $table->foreignId('subcontract_order_id')
                ->nullable()
                ->after('purchase_order_id')
                ->constrained('subcontract_orders')
                ->restrictOnDelete();
            $table->decimal('subcontract_conversion_cost', 18, 2)
                ->default(0)
                ->after('base_total_cost');

            $table->index(['company_id', 'subcontract_order_id'], 'goods_receipts_company_subcontract_order_idx');
        });

        Schema::table('goods_receipt_items', function (Blueprint $table) {
            $table->foreignId('purchase_order_item_id')->nullable()->change();
            $table->foreignId('subcontract_order_item_id')
                ->nullable()
                ->after('purchase_order_item_id')
                ->constrained('subcontract_order_items')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Baris subkontrak dihapus lebih dulu agar kolom PO dapat dikembalikan menjadi NOT NULL.
        DB::table('goods_receipt_items')->whereNotNull('subcontract_order_item_id')->delete();
        DB::table('goods_receipts')->whereNotNull('subcontract_order_id')->delete();

        Schema::table('goods_receipt_items', function (Blueprint $table) {
            $table->dropForeign(['subcontract_order_item_id']);
            $table->dropColumn('subcontract_order_item_id');
            $table->foreignId('purchase_order_item_id')->nullable(false)->change();
        });

        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->dropForeign(['subcontract_order_id']);
            $table->dropIndex('goods_receipts_company_subcontract_order_idx');
            $table->dropColumn(['subcontract_order_id', 'subcontract_conversion_cost']);
            $table->foreignId('purchase_order_id')->nullable(false)->change();
        });
    }
};

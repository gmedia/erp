<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alokasi bin pada baris GR dan DO (T5C1-PR3, #1311).
 *
 * Aditif di atas `stock_movements.warehouse_id`: kolom nullable sehingga dokumen lama dan
 * alur non-bin tetap memakai posting level gudang. FK RESTRICT agar bin yang masih dirujuk
 * baris dokumen tidak dapat dihapus (controller juga memberi 422 lebih dulu).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipt_items', function (Blueprint $table): void {
            $table->foreignId('warehouse_bin_id')
                ->nullable()
                ->after('unit_id')
                ->constrained('warehouse_bins')
                ->restrictOnDelete();
        });

        Schema::table('delivery_order_items', function (Blueprint $table): void {
            $table->foreignId('warehouse_bin_id')
                ->nullable()
                ->after('unit_id')
                ->constrained('warehouse_bins')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipt_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('warehouse_bin_id');
        });

        Schema::table('delivery_order_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('warehouse_bin_id');
        });
    }
};

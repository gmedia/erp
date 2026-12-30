<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Satuan tambahan per produk dan faktor konversi pada baris dokumen pembelian (#2246).
 *
 * `conversion_factor` = isi satu satuan baris dalam satuan stok produk. Baris lama bernilai 1, jadi artinya tidak berubah.
 */
return new class extends Migration
{
    private const ITEM_TABLES = [
        'purchase_request_items',
        'purchase_order_items',
        'goods_receipt_items',
        'supplier_return_items',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('product_unit_conversions')) {
            Schema::create('product_unit_conversions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
                $table->decimal('factor', 15, 4);
                $table->timestamps();

                $table->unique(['product_id', 'unit_id']);
            });
        }

        foreach (self::ITEM_TABLES as $tableName) {
            if (Schema::hasColumn($tableName, 'conversion_factor')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->decimal('conversion_factor', 15, 4)->default(1)->after('unit_id');
            });
        }
    }

    public function down(): void
    {
        foreach (self::ITEM_TABLES as $tableName) {
            if (! Schema::hasColumn($tableName, 'conversion_factor')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('conversion_factor');
            });
        }

        Schema::dropIfExists('product_unit_conversions');
    }
};

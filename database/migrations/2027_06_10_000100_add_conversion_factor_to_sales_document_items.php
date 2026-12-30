<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Faktor konversi pada baris dokumen penjualan (#2251), pasangan kolom yang sama di dokumen pembelian (#2246).
 *
 * `conversion_factor` = isi satu satuan baris dalam satuan stok produk. Baris lama bernilai 1, jadi artinya tidak berubah.
 */
return new class extends Migration
{
    private const ITEM_TABLES = [
        'sales_quotation_items',
        'sales_order_items',
        'delivery_order_items',
        'sales_return_items',
    ];

    public function up(): void
    {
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
    }
};

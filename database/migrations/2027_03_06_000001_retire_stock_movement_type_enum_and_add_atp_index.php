<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retire ENUM `stock_movements.movement_type` menjadi VARCHAR(40) (Track 7C PR1, #1578).
 *
 * Aditif & idempoten: seluruh 23 nilai lama tetap valid, tetapi tipe movement baru
 * (mis. `cutover_opening`, `wms_offline_pick`) tidak lagi memerlukan migrasi ENUM.
 * Indeks komposit `(company_id, warehouse_id, product_id, moved_at)` mempercepat lookup
 * saldo terakhir/ledger per perusahaan-gudang-produk; indeks lama
 * `(company_id, warehouse_id, product_id)` tidak diubah sehingga tidak ada duplikasi.
 *
 * `down()` menghapus baris bertipe non-legacy lalu mengembalikan ENUM 23 nilai agar
 * penyempitan kolom aman di MariaDB/MySQL dan SQLite.
 */
return new class extends Migration
{
    private const INDEX_NAME = 'stock_movements_company_warehouse_product_moved_idx';

    /**
     * 23 nilai ENUM legacy terakhir (migrasi 2027_01_14_000005).
     *
     * @var list<string>
     */
    private const LEGACY_TYPES = [
        'goods_receipt',
        'supplier_return',
        'transfer_out',
        'transfer_in',
        'adjustment_in',
        'adjustment_out',
        'production_consume',
        'production_output',
        'sales',
        'sales_return',
        'goods_receipt_reversal',
        'supplier_return_reversal',
        'adjustment_reversal',
        'transfer_out_reversal',
        'transfer_in_reversal',
        'sales_reversal',
        'sales_return_reversal',
        'landed_cost_adjustment',
        'landed_cost_reversal',
        'production_consume_reversal',
        'production_output_reversal',
        'pos_return',
        'subcontract_issue',
    ];

    public function up(): void
    {
        // Schema builder `change()` dikompilasi menjadi MODIFY ... VARCHAR(40) NOT NULL di
        // MariaDB/MySQL dan rebuild tabel tanpa CHECK ENUM di SQLite.
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->string('movement_type', 40)->change();
        });

        if (! Schema::hasIndex('stock_movements', ['company_id', 'warehouse_id', 'product_id', 'moved_at'])) {
            Schema::table('stock_movements', function (Blueprint $table): void {
                $table->index(
                    ['company_id', 'warehouse_id', 'product_id', 'moved_at'],
                    self::INDEX_NAME,
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('stock_movements', self::INDEX_NAME)) {
            Schema::table('stock_movements', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX_NAME);
            });
        }

        DB::table('stock_movements')
            ->whereNotIn('movement_type', self::LEGACY_TYPES)
            ->delete();

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->enum('movement_type', self::LEGACY_TYPES)->change();
        });
    }
};

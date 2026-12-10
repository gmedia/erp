<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Movement retur produk POS native (T6C-POS-PR9, #1260): `pos_return` mengembalikan barang yang
 * dibeli pelanggan ke gudang terminal, baik karena void pesanan selesai maupun refund
 * `product_return`. Aditif: 21 nilai (migrasi 2026_12_30_000042) menjadi 22 nilai.
 */
return new class extends Migration
{
    private const NEW_TYPE = 'pos_return';

    private const TYPES = [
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
    ];

    public function up(): void
    {
        $this->setEnum(self::TYPES);
    }

    public function down(): void
    {
        // Baris movement bertipe baru harus dihapus lebih dulu agar ENUM yang lebih sempit tidak
        // gagal (truncation) saat MariaDB memvalidasi ulang kolom.
        DB::table('stock_movements')
            ->where('movement_type', self::NEW_TYPE)
            ->delete();

        $this->setEnum(array_values(array_diff(self::TYPES, [self::NEW_TYPE])));
    }

    /**
     * @param  array<int, string>  $types
     */
    private function setEnum(array $types): void
    {
        // SQLite tidak mengenal ENUM/MODIFY; kolom diperlakukan sebagai teks bebas di sana.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $list = implode(',', array_map(fn (string $type): string => "'{$type}'", $types));

        DB::statement("ALTER TABLE stock_movements MODIFY movement_type ENUM({$list}) NOT NULL");
    }
};

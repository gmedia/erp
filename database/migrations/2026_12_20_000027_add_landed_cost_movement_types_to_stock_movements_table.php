<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Movement landed cost (T2B-PR7, #1015): `landed_cost_adjustment` (menambah nilai persediaan) dan
 * `landed_cost_reversal` (membalik nilai saat landed cost dibatalkan). Keduanya tidak mengubah
 * kuantitas fisik; hanya average_cost yang bergerak.
 *
 * Aditif: 17 nilai (migrasi 2026_12_10_000027) menjadi 19 nilai. down() mengembalikan 17 nilai.
 */
return new class extends Migration
{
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
    ];

    public function up(): void
    {
        $this->setEnum(self::TYPES);
    }

    public function down(): void
    {
        // Baris movement bertipe baru harus dihapus lebih dulu, agar ENUM yang lebih sempit tidak
        // gagal (truncation) saat MariaDB memvalidasi ulang kolom.
        DB::table('stock_movements')
            ->whereIn('movement_type', ['landed_cost_adjustment', 'landed_cost_reversal'])
            ->delete();

        $this->setEnum(array_slice(self::TYPES, 0, 17));
    }

    /**
     * @param  array<int, string>  $types
     */
    private function setEnum(array $types): void
    {
        $list = implode(',', array_map(fn (string $type): string => "'{$type}'", $types));

        DB::statement("ALTER TABLE stock_movements MODIFY movement_type ENUM({$list}) NOT NULL");
    }
};

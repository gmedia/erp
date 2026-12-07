<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Movement pembalikan produksi (T4B-PR1, #1071): `production_consume_reversal` (mengembalikan
 * material yang dikonsumsi) dan `production_output_reversal` (menarik kembali barang jadi).
 *
 * Aditif: 19 nilai (migrasi 2026_12_20_000027) menjadi 21 nilai. down() mengembalikan 19 nilai.
 */
return new class extends Migration
{
    private const NEW_TYPES = ['production_consume_reversal', 'production_output_reversal'];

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
            ->whereIn('movement_type', self::NEW_TYPES)
            ->delete();

        $this->setEnum(array_values(array_diff(self::TYPES, self::NEW_TYPES)));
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

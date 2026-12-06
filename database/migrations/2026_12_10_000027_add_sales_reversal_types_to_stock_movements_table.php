<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Movement pembalik O2C (T1B-PR7, blueprint §3.3 #3 & §5): `sales_reversal` dan
 * `sales_return_reversal`. Tanpa keduanya, StockPostingService::reverseDocument() akan gagal
 * dengan ENUM truncation di MariaDB saat DeliveryOrder atau SalesReturn dibatalkan.
 *
 * Aditif: 15 nilai (migrasi 2026_11_23_100100) menjadi 17 nilai. down() mengembalikan 15 nilai.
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
    ];

    public function up(): void
    {
        $this->setEnum(self::TYPES);
    }

    public function down(): void
    {
        $this->setEnum(array_slice(self::TYPES, 0, 15));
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

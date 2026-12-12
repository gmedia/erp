<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Movement pengeluaran komponen ke subkontraktor (T6B-PR5, #1343): `subcontract_issue`.
 *
 * Aditif: 22 nilai (migrasi 2027_01_01_000001) menjadi 23 nilai. `down()` menghapus baris bertipe
 * baru lebih dulu agar MariaDB tidak menolak penyempitan ENUM.
 */
return new class extends Migration
{
    private const NEW_TYPE = 'subcontract_issue';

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
        'subcontract_issue',
    ];

    public function up(): void
    {
        $this->setEnum(self::TYPES);
    }

    public function down(): void
    {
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
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $list = implode(',', array_map(fn (string $type): string => "'{$type}'", $types));

        DB::statement("ALTER TABLE stock_movements MODIFY movement_type ENUM({$list}) NOT NULL");
    }
};

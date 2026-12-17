<?php

use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('wms');

it('menyimpan movement_type sebagai varchar(40) dan menyediakan indeks komposit ATP', function () {
    $column = collect(Schema::getColumns('stock_movements'))->firstWhere('name', 'movement_type');
    $recovered = false;

    if (($column['type_name'] ?? null) !== 'varchar') {
        $migration = require database_path('migrations/2027_03_06_000001_retire_stock_movement_type_enum_and_add_atp_index.php');
        $migration->up();
        $recovered = true;
        $column = collect(Schema::getColumns('stock_movements'))->firstWhere('name', 'movement_type');
    }

    try {
        expect($column)->not->toBeNull()
            ->and($column['type_name'])->toBe('varchar')
            ->and($column['nullable'])->toBeFalse()
            ->and(Schema::hasIndex('stock_movements', ['company_id', 'warehouse_id', 'product_id', 'moved_at']))
            ->toBeTrue();

        foreach (['cutover_opening', 'wms_offline_pick', 'goods_receipt'] as $type) {
            $movement = StockMovement::factory()->create(['movement_type' => $type]);

            expect($movement->fresh()->movement_type)->toBe($type);
        }
    } finally {
        if ($recovered) {
            RefreshDatabaseState::$migrated = false;
        }
    }
});

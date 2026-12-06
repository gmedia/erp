<?php

use App\Models\Branch;
use App\Models\DocumentLotAllocation;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('wms');

/**
 * Setiap tes membuat datanya sendiri (mandiri). Tidak bergantung pada data tes lain.
 */
function wmsMigration(string $file): object
{
    // Migrasi repo berupa anonymous class (`return new class`), jadi berkas di-require
    // lewat Filesystem seperti Migrator, lalu hasilnya di-cache per path agar tidak redeclare.
    static $cache = [];
    $path = database_path("migrations/{$file}");

    return $cache[$path] ??= app('files')->getRequire($path);
}

it('default tracking_mode none dan picking_strategy fifo pada produk lama', function () {
    $product = Product::factory()->create();

    $fresh = Product::query()->findOrFail($product->id);

    expect($fresh->tracking_mode)->toBe('none')
        ->and($fresh->picking_strategy)->toBe('fifo')
        ->and($fresh->shelf_life_days)->toBeNull()
        ->and($fresh->requiresTracking())->toBeFalse()
        ->and($fresh->usesLotTracking())->toBeFalse()
        ->and($fresh->usesSerialTracking())->toBeFalse();
});

it('helper tracking membaca tracking_mode lot dan serial', function () {
    $lotProduct = Product::factory()->create(['tracking_mode' => Product::TRACKING_LOT]);
    $serialProduct = Product::factory()->create(['tracking_mode' => Product::TRACKING_SERIAL]);

    expect($lotProduct->usesLotTracking())->toBeTrue()
        ->and($lotProduct->requiresTracking())->toBeTrue()
        ->and($serialProduct->usesSerialTracking())->toBeTrue()
        ->and($serialProduct->requiresTracking())->toBeTrue();
});

it('ProductLot memakai ulid sebagai route key', function () {
    $lot = ProductLot::factory()->create();

    expect($lot->getRouteKeyName())->toBe('ulid')
        ->and($lot->ulid)->toHaveLength(26)
        ->and($lot->getRouteKey())->toBe($lot->ulid);
});

it('ProductSerial memakai ulid sebagai route key', function () {
    $serial = ProductSerial::factory()->create();

    expect($serial->getRouteKeyName())->toBe('ulid')
        ->and($serial->ulid)->toHaveLength(26)
        ->and($serial->getRouteKey())->toBe($serial->ulid);
});

it('unique (warehouse_id, product_id, lot_number) menolak duplikat', function () {
    $lot = ProductLot::factory()->create(['lot_number' => 'LOT-DUP-1']);

    expect(fn () => ProductLot::factory()->create([
        'branch_id' => $lot->branch_id,
        'warehouse_id' => $lot->warehouse_id,
        'product_id' => $lot->product_id,
        'lot_number' => 'LOT-DUP-1',
    ]))->toThrow(QueryException::class);

    // Lot number sama di gudang berbeda diizinkan.
    $otherWarehouse = Warehouse::factory()->create();

    expect(ProductLot::factory()->create([
        'branch_id' => $lot->branch_id,
        'warehouse_id' => $otherWarehouse->id,
        'product_id' => $lot->product_id,
        'lot_number' => 'LOT-DUP-1',
    ]))->toBeInstanceOf(ProductLot::class);
});

it('unique (product_id, serial_number) menolak duplikat serial', function () {
    $serial = ProductSerial::factory()->create(['serial_number' => 'SN-DUP-1']);

    expect(fn () => ProductSerial::factory()->create([
        'branch_id' => $serial->branch_id,
        'product_id' => $serial->product_id,
        'serial_number' => 'SN-DUP-1',
    ]))->toThrow(QueryException::class);
});

it('availableQuantity mengurangi reserved dari on hand dengan bcmath', function () {
    $lot = ProductLot::factory()->make([
        'qty_on_hand' => '10.50',
        'qty_reserved' => '3.25',
    ]);

    expect($lot->availableQuantity())->toBe('7.25');

    $lot->qty_on_hand = '0.10';
    $lot->qty_reserved = '0.30';

    expect($lot->availableQuantity())->toBe('-0.20');
});

it('StockMovement::lotAllocations mengembalikan rincian lot dan serial', function () {
    $movement = StockMovement::factory()->create();
    $lot = ProductLot::factory()->create([
        'product_id' => $movement->product_id,
        'warehouse_id' => $movement->warehouse_id,
    ]);

    $allocation = StockMovementLot::query()->create([
        'stock_movement_id' => $movement->id,
        'product_lot_id' => $lot->id,
        'quantity' => '4.00',
        'unit_cost' => '1500.00',
    ]);

    $movement->refresh();

    expect($movement->lotAllocations)->toHaveCount(1)
        ->and($movement->lotAllocations->first()->id)->toBe($allocation->id)
        ->and($movement->lotAllocations->first()->lot->id)->toBe($lot->id);
});

it('DocumentLotAllocation memakai morph document_item_type dan document_item_id', function () {
    $lot = ProductLot::factory()->create();

    $allocation = DocumentLotAllocation::query()->create([
        'document_item_type' => 'delivery_order_items',
        'document_item_id' => 987,
        'product_lot_id' => $lot->id,
        'lot_number' => $lot->lot_number,
        'expiry_date' => $lot->expiry_date,
        'quantity' => '2.00',
    ]);

    $fresh = DocumentLotAllocation::query()->findOrFail($allocation->id);

    expect($fresh->document_item_type)->toBe('delivery_order_items')
        ->and($fresh->document_item_id)->toBe(987)
        ->and($fresh->lot->id)->toBe($lot->id)
        ->and(DocumentLotAllocation::query()
            ->where('document_item_type', 'delivery_order_items')
            ->where('document_item_id', 987)
            ->count())->toBe(1);
});

it('down() migrasi lot serial melepas tabel dan tiga kolom products secara bersih', function () {
    // DDL di MariaDB melakukan implicit commit, jadi rollback transaksi tidak bisa dipakai di sini.
    // Tes ini memakai DB yang di-refresh RefreshDatabase; state dikembalikan lewat up() di akhir.
    $migration = wmsMigration('2026_12_20_000020_create_wms_lot_serial_tables.php');

    $migration->down();

    expect(Schema::hasTable('product_lots'))->toBeFalse()
        ->and(Schema::hasTable('product_serials'))->toBeFalse()
        ->and(Schema::hasTable('stock_movement_lots'))->toBeFalse()
        ->and(Schema::hasTable('document_lot_allocations'))->toBeFalse()
        ->and(Schema::hasColumn('products', 'tracking_mode'))->toBeFalse()
        ->and(Schema::hasColumn('products', 'picking_strategy'))->toBeFalse()
        ->and(Schema::hasColumn('products', 'shelf_life_days'))->toBeFalse();

    $migration->up();

    expect(Schema::hasTable('product_lots'))->toBeTrue()
        ->and(Schema::hasColumn('products', 'tracking_mode'))->toBeTrue();
});

it('izin WMS terdaftar dengan parent dan anak, dan down() menghapus anak lalu induk kosong', function () {
    $migration = wmsMigration('2026_12_20_000021_add_wms_permissions.php');

    $migration->up();

    $parent = Permission::query()->where('name', 'landed_cost')->firstOrFail();

    expect(Permission::query()->where('parent_id', $parent->id)->count())->toBe(4)
        ->and(Permission::query()->where('name', 'product_lot.override_expired')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'warehouse_reorder_point.delete')->exists())->toBeTrue();

    // Idempoten: menjalankan up() ulang tidak menggandakan izin.
    $migration->up();

    expect(Permission::query()->where('name', 'landed_cost')->count())->toBe(1)
        ->and(Permission::query()->where('parent_id', $parent->id)->count())->toBe(4);

    DB::beginTransaction();

    try {
        $migration->down();

        expect(Permission::query()->where('name', 'landed_cost')->exists())->toBeFalse()
            ->and(Permission::query()->where('name', 'landed_cost.post')->exists())->toBeFalse()
            ->and(Permission::query()->where('name', 'product_lot')->exists())->toBeFalse();
    } finally {
        DB::rollBack();
    }
});

it('factory ProductLot dan ProductSerial membuat baris valid lewat relasi', function () {
    $branch = Branch::factory()->create();

    $lot = ProductLot::factory()->create(['branch_id' => $branch->id]);

    expect($lot->branch_id)->toBe($branch->id)
        ->and($lot->status)->toBe(ProductLot::STATUS_ACTIVE)
        ->and($lot->product->usesLotTracking())->toBeTrue();
});

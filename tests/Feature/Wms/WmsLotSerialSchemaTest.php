<?php

use App\Models\Branch;
use App\Models\Company;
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
use Illuminate\Foundation\Testing\RefreshDatabaseState;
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

it('down() migrasi lot serial melepas tabel dan tiga kolom products, lalu up() memulihkannya', function () {
    // DDL di MariaDB melakukan implicit commit, jadi rollback transaksi tidak bisa dipakai di sini.
    // try/finally memastikan skema dipulihkan lewat up() meski asersi gagal, agar shard Pest tidak tercemar.
    $migration = wmsMigration('2026_12_20_000020_create_wms_lot_serial_tables.php');
    $dependentFile = '2026_12_30_000044_extend_production_orders_tables.php';
    $dependent = is_file(database_path("migrations/{$dependentFile}"))
        ? wmsMigration($dependentFile)
        : null;
    $rolledBackDependent = false;

    $qcInspectionFile = '2027_01_12_000002_create_qc_inspections_table.php';
    $qcInspection = is_file(database_path("migrations/{$qcInspectionFile}"))
        ? wmsMigration($qcInspectionFile)
        : null;
    $rolledBackQcInspection = false;

    $qcInspectionPlanFile = '2027_01_12_000001_create_qc_inspection_plans_table.php';
    $qcInspectionPlan = is_file(database_path("migrations/{$qcInspectionPlanFile}"))
        ? wmsMigration($qcInspectionPlanFile)
        : null;
    $rolledBackQcInspectionPlan = false;

    $qcLotDispositionFile = '2027_01_12_000004_create_qc_lot_dispositions_table.php';
    $qcLotDisposition = is_file(database_path("migrations/{$qcLotDispositionFile}"))
        ? wmsMigration($qcLotDispositionFile)
        : null;
    $rolledBackQcLotDisposition = false;

    try {
        // Migrasi 000044 menambah FK production_order_items.product_lot_id -> product_lots; lepas dulu sebelum 000020 down().
        if ($dependent !== null && Schema::hasColumn('production_order_items', 'product_lot_id')) {
            $dependent->down();
            $rolledBackDependent = true;
        }

        // T6B-PR4 menambah FK qc_lot_dispositions ke product_lots dan qc_inspections; lepas paling akhir dibuat.
        if ($qcLotDisposition !== null && Schema::hasTable('qc_lot_dispositions')) {
            $qcLotDisposition->down();
            $rolledBackQcLotDisposition = true;
        }

        // T6B-PR3 menambah FK qc_inspections.product_lot_id -> product_lots; lepas anak sebelum induk.
        if ($qcInspection !== null && Schema::hasTable('qc_inspections')) {
            $qcInspection->down();
            $rolledBackQcInspection = true;
        }

        if ($qcInspectionPlan !== null && Schema::hasTable('qc_inspection_plans')) {
            $qcInspectionPlan->down();
            $rolledBackQcInspectionPlan = true;
        }

        $migration->down();

        expect(Schema::hasTable('product_lots'))->toBeFalse()
            ->and(Schema::hasTable('product_serials'))->toBeFalse()
            ->and(Schema::hasTable('stock_movement_lots'))->toBeFalse()
            ->and(Schema::hasTable('document_lot_allocations'))->toBeFalse()
            ->and(Schema::hasColumn('products', 'tracking_mode'))->toBeFalse()
            ->and(Schema::hasColumn('products', 'picking_strategy'))->toBeFalse()
            ->and(Schema::hasColumn('products', 'shelf_life_days'))->toBeFalse();
    } finally {
        if (! Schema::hasTable('product_lots')) {
            $migration->up();
        }

        if ($rolledBackQcInspectionPlan && $qcInspectionPlan !== null) {
            $qcInspectionPlan->up();
        }

        if ($rolledBackQcInspection && $qcInspection !== null) {
            $qcInspection->up();
        }

        if ($rolledBackQcLotDisposition && $qcLotDisposition !== null) {
            $qcLotDisposition->up();
        }

        if ($rolledBackDependent && $dependent !== null) {
            $dependent->up();
        }

        RefreshDatabaseState::$migrated = false;
    }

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

it('down() izin WMS mempertahankan induk yang masih punya anak non-WMS', function () {
    $migration = wmsMigration('2026_12_20_000021_add_wms_permissions.php');

    $migration->up();

    $parent = Permission::query()->where('name', 'product_lot')->firstOrFail();
    $extra = Permission::query()->create([
        'name' => 'product_lot.custom_extra',
        'display_name' => 'Custom Extra Product Lot',
        'parent_id' => $parent->id,
    ]);

    try {
        $migration->down();

        expect(Permission::query()->where('name', 'product_lot.create')->exists())->toBeFalse()
            ->and(Permission::query()->where('name', 'product_lot.override_expired')->exists())->toBeFalse()
            ->and(Permission::query()->where('name', 'product_lot')->exists())->toBeTrue()
            ->and(Permission::query()->whereKey($extra->id)->exists())->toBeTrue();
    } finally {
        // Pulihkan: hapus izin ekstra uji, lalu jalankan up() agar keadaan kembali utuh.
        Permission::query()->whereKey($extra->id)->delete();
        $migration->up();
    }
});

it('factory ProductLot membuat lot dengan cabang, gudang, dan company konsisten', function () {
    $lot = ProductLot::factory()->create();

    expect($lot->status)->toBe(ProductLot::STATUS_ACTIVE)
        ->and($lot->notes)->toBeNull()
        ->and($lot->product->usesLotTracking())->toBeTrue()
        ->and($lot->warehouse->branch_id)->toBe($lot->branch_id)
        ->and($lot->company_id)->toBe(Company::query()->orderBy('id')->value('id'));
});

it('factory ProductSerial membuat serial dengan relasi valid dan notes null', function () {
    $serial = ProductSerial::factory()->create();

    expect($serial->status)->toBe(ProductSerial::STATUS_IN_STOCK)
        ->and($serial->notes)->toBeNull()
        ->and($serial->product->usesSerialTracking())->toBeTrue()
        ->and($serial->warehouse->branch_id)->toBe($serial->branch_id)
        ->and($serial->company_id)->toBe(Company::query()->orderBy('id')->value('id'))
        ->and($serial->getRouteKey())->toBe($serial->ulid);
});

it('factory tetap membuat baris saat tabel companies kosong (company_id null)', function () {
    // Branch dibuat dulu (membawa company-nya sendiri), baru companies dikosongkan dalam transaksi
    // yang di-rollback. FK dinonaktifkan hanya untuk sesi ini agar baris seed tidak menghalangi DELETE.
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = Product::factory()->create(['tracking_mode' => Product::TRACKING_LOT, 'branch_id' => $branch->id]);

    DB::beginTransaction();

    try {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('companies')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        // Semua relasi sudah eksplisit, jadi tidak ada factory yang membuat company baru di tengah tes.
        $lot = ProductLot::factory()->create([
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
        ]);

        expect($lot->company_id)->toBeNull();
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        DB::rollBack();
    }
});

it('factory memakai company id pertama walau id company bukan 1', function () {
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = Product::factory()->create(['tracking_mode' => Product::TRACKING_LOT, 'branch_id' => $branch->id]);

    DB::beginTransaction();

    try {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('companies')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $company = Company::factory()->create(['id' => 7]);

        $lot = ProductLot::factory()->create([
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
        ]);

        expect($lot->company_id)->toBe($company->id)
            ->and($lot->company_id)->not->toBe(1);
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        DB::rollBack();
    }
});

it('relasi Product lots dan serials mengembalikan baris induknya saja', function () {
    $lotProduct = Product::factory()->create(['tracking_mode' => Product::TRACKING_LOT]);
    $serialProduct = Product::factory()->create(['tracking_mode' => Product::TRACKING_SERIAL]);

    $lot = ProductLot::factory()->create(['product_id' => $lotProduct->id]);
    $serial = ProductSerial::factory()->create(['product_id' => $serialProduct->id]);

    expect($lotProduct->lots()->pluck('id')->all())->toBe([$lot->id])
        ->and($serialProduct->serials()->pluck('id')->all())->toBe([$serial->id])
        ->and($lotProduct->serials()->count())->toBe(0);
});

it('relasi ProductLot serials dan movementLots serta ProductSerial lot dan warehouse', function () {
    $lot = ProductLot::factory()->create();
    $serial = ProductSerial::factory()->create([
        'product_lot_id' => $lot->id,
    ]);

    $movement = StockMovement::factory()->create();
    $allocation = StockMovementLot::query()->create([
        'stock_movement_id' => $movement->id,
        'product_lot_id' => $lot->id,
        'product_serial_id' => $serial->id,
        'quantity' => '1.00',
        'unit_cost' => '0.00',
    ]);

    expect($lot->serials->pluck('id')->all())->toBe([$serial->id])
        ->and($lot->movementLots->pluck('id')->all())->toBe([$allocation->id])
        ->and($serial->lot->id)->toBe($lot->id)
        ->and($serial->warehouse->id)->toBe($serial->warehouse_id)
        ->and($allocation->serial->id)->toBe($serial->id);
});

it('availableQuantity aman untuk qty null, kosong, dan negatif', function () {
    $lot = ProductLot::factory()->make([
        'qty_on_hand' => null,
        'qty_reserved' => null,
    ]);

    expect($lot->availableQuantity())->toBe('0.00');

    $lot->qty_on_hand = '5.00';
    $lot->qty_reserved = null;

    expect($lot->availableQuantity())->toBe('5.00');

    $lot->qty_on_hand = '-2.50';
    $lot->qty_reserved = '1.00';

    expect($lot->availableQuantity())->toBe('-3.50');
});

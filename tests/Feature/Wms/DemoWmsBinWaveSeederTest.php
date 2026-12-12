<?php

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use Database\Seeders\DemoWmsBinWaveSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('wms');

function demoWmsCounts(): array
{
    return [
        'warehouses' => Warehouse::query()->where('code', 'GD-BDG')->count(),
        'bins' => WarehouseBin::query()->count(),
        'products' => Product::query()->count(),
        'waves' => WarehousePickWave::query()->count(),
        'tasks' => WarehousePickTask::query()->count(),
        'allocations' => WarehousePickTaskAllocation::query()->count(),
        'movements' => StockMovement::query()->whereNotNull('warehouse_bin_id')->count(),
    ];
}

it('idempoten dan mencakup seluruh zona, rak, bin, serta tahap wave', function () {
    (new DemoWmsBinWaveSeeder)->run();

    $first = demoWmsCounts();

    expect($first['warehouses'])->toBe(1)
        ->and($first['bins'])->toBe(11)
        ->and($first['products'])->toBe(4)
        ->and($first['waves'])->toBe(6)
        ->and($first['tasks'])->toBe(9)
        ->and($first['allocations'])->toBe(2)
        ->and($first['movements'])->toBe(8);

    (new DemoWmsBinWaveSeeder)->run();

    expect(demoWmsCounts())->toBe($first);

    $statuses = WarehousePickWave::query()->pluck('status')->unique()->values()->all();

    expect($statuses)->toContain(
        WarehousePickWave::STATUS_DRAFT,
        WarehousePickWave::STATUS_RELEASED,
        WarehousePickWave::STATUS_IN_PROGRESS,
        WarehousePickWave::STATUS_COMPLETED,
        WarehousePickWave::STATUS_CANCELLED,
    )->and(WarehousePickWave::query()->where('picking_mode', WarehousePickWave::PICKING_MODE_BATCH)->exists())
        ->toBeTrue();

    $taskStatuses = WarehousePickTask::query()->pluck('status')->unique()->values()->all();
    expect($taskStatuses)->toContain(
        WarehousePickTask::STATUS_PENDING,
        WarehousePickTask::STATUS_PICKED,
        WarehousePickTask::STATUS_SHORT_PICKED,
        WarehousePickTask::STATUS_CANCELLED,
    );

    $allocationStatuses = WarehousePickTaskAllocation::query()->pluck('status')->unique()->values()->all();
    expect($allocationStatuses)->toContain(
        WarehousePickTaskAllocation::STATUS_PENDING,
        WarehousePickTaskAllocation::STATUS_SORTED,
    );

    $binTypes = WarehouseBin::query()->pluck('bin_type')->unique()->values()->all();

    expect($binTypes)->toContain('receiving', 'storage', 'pick_face', 'staging', 'quarantine');
});

it('menulis stok hanya ke gudang demo dan menjaga rantai saldo movement', function () {
    (new DemoWmsBinWaveSeeder)->run();

    $warehouse = Warehouse::query()->where('code', 'GD-BDG')->firstOrFail();
    $movements = StockMovement::query()
        ->whereNotNull('warehouse_bin_id')
        ->orderBy('product_id')
        ->orderBy('warehouse_id')
        ->orderBy('moved_at')
        ->orderBy('id')
        ->get();

    expect($movements)->not->toBeEmpty()
        ->and($movements->every(fn (StockMovement $movement): bool => (int) $movement->warehouse_id === (int) $warehouse->id))
        ->toBeTrue();

    $balances = [];

    foreach ($movements as $movement) {
        $key = $movement->product_id . ':' . $movement->warehouse_id;
        $balances[$key] = bcadd(
            $balances[$key] ?? '0.00',
            bcsub((string) $movement->quantity_in, (string) $movement->quantity_out, 2),
            2,
        );

        expect(bcadd((string) $movement->balance_after, '0', 2))->toBe($balances[$key]);
    }
});

it('tidak memakai kata terlarang pada field yang terlihat pengguna', function () {
    (new DemoWmsBinWaveSeeder)->run();

    $text = implode(' ', [
        ...Warehouse::query()->pluck('name')->all(),
        ...WarehouseBin::query()->pluck('code')->all(),
        ...WarehouseBin::query()->pluck('barcode')->filter()->all(),
        ...Product::query()->pluck('name')->all(),
        ...Product::query()->pluck('code')->all(),
        ...WarehousePickWave::query()->pluck('wave_number')->all(),
    ]);

    expect($text)->not->toMatch('/\b(sample|sampel|dummy|lorem|contoh|demo|test)\b/i');
});

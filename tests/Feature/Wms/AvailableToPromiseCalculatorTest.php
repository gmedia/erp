<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\DeliveryOrderItem;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehousePickWave;
use App\Models\WmsPickReservation;
use App\Services\Inventory\AvailableToPromiseCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('wms');

function atpSeedMovement(
    Company $company,
    Warehouse $warehouse,
    Product $product,
    string $balance,
    ?Carbon $movedAt = null,
): StockMovement {
    return StockMovement::factory()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $balance,
        'quantity_out' => '0.00',
        'balance_after' => $balance,
        'unit_cost' => '1000.00',
        'average_cost_after' => '1000.00',
        'moved_at' => $movedAt ?? Carbon::now(),
        'created_by' => null,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function atpSalesHold(
    Company $company,
    Branch $branch,
    Warehouse $warehouse,
    Product $product,
    string $quantity,
    array $overrides = [],
): StockReservation {
    [$order, $items] = wmsPickSalesOrder($company, $branch, $warehouse, [$product->id => $quantity]);

    return StockReservation::factory()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'sales_order_id' => $order->id,
        'sales_order_item_id' => $items[$product->id]->id,
        'reserved_qty' => $quantity,
        'fulfilled_qty' => '0.00',
        'released_qty' => '0.00',
        'status' => StockReservation::STATUS_ACTIVE,
        'expires_at' => null,
    ], $overrides));
}

function atpHoldForDeliveryItem(
    Company $company,
    Branch $branch,
    Warehouse $warehouse,
    Product $product,
    DeliveryOrderItem $item,
    string $quantity,
): StockReservation {
    return StockReservation::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'sales_order_id' => $item->deliveryOrder->sales_order_id,
        'sales_order_item_id' => $item->sales_order_item_id,
        'reserved_qty' => $quantity,
        'fulfilled_qty' => '0.00',
        'released_qty' => '0.00',
        'status' => StockReservation::STATUS_ACTIVE,
        'expires_at' => null,
    ]);
}

/**
 * @param  list<int>  $deliveryOrderIds
 */
function atpCreateReleasedWave(
    User $user,
    Warehouse $warehouse,
    array $deliveryOrderIds,
    ?int $stagingBinId = null,
    string $pickingMode = WarehousePickWave::PICKING_MODE_WAVE,
): WarehousePickWave {
    Sanctum::actingAs($user, ['*']);

    $payload = [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => $pickingMode,
        'delivery_order_ids' => $deliveryOrderIds,
    ];

    if ($stagingBinId !== null) {
        $payload['staging_bin_id'] = $stagingBinId;
    }

    $waveUlid = postJson('/api/warehouse-pick-waves', $payload)->assertCreated()->json('data.ulid');
    postJson("/api/warehouse-pick-waves/{$waveUlid}/release")->assertOk();

    return WarehousePickWave::query()->where('ulid', $waveUlid)->firstOrFail();
}

it('menghitung ATP dari saldo terakhir dikurangi hold SO, hold WMS, buffer dan lantai nol', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-ATP-MIX', '40.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '40.00');
    atpSeedMovement($company, $warehouse, $product, '99.00', Carbon::now()->subDay());

    atpSalesHold($company, $branch, $warehouse, $product, '5.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    atpCreateReleasedWave($user, $warehouse, [$order->id]);

    expect(WmsPickReservation::query()->sole()->status)->toBe(WmsPickReservation::STATUS_ACTIVE);

    $calculator = app(AvailableToPromiseCalculator::class);

    expect($calculator->availableToPromise($company->id, $warehouse->id, $product->id))->toBe(31.0)
        ->and($calculator->availableToPromise($company->id, $warehouse->id, $product->id, 3))->toBe(28.0)
        ->and($calculator->availableToPromise($company->id, $warehouse->id, $product->id, 100))->toBe(0.0)
        ->and($calculator->availableToPromiseMap($company->id, $warehouse->id, [$product->id], [$product->id => 3]))
        ->toBe([$product->id => 28.0]);
});

it('tidak mengurangi ganda hold SO yang sama dengan reservasi picking WMS aktif', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-ATP-DEDUPE', '20.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '20.00');

    [$order, $items] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '10.00']);
    atpHoldForDeliveryItem($company, $branch, $warehouse, $product, $items[0], '10.00');
    atpCreateReleasedWave($user, $warehouse, [$order->id]);

    expect(StockReservation::query()->sole()->status)->toBe(StockReservation::STATUS_ACTIVE)
        ->and(WmsPickReservation::query()->sole()->status)->toBe(WmsPickReservation::STATUS_ACTIVE)
        ->and(WmsPickReservation::query()->sole()->reserved_qty)->toBe('10.0000');

    $calculator = app(AvailableToPromiseCalculator::class);

    expect($calculator->availableToPromise($company->id, $warehouse->id, $product->id))->toBe(10.0)
        ->and($calculator->availableToPromise($company->id, $warehouse->id, $product->id, 2))->toBe(8.0);
});

it('tidak mengurangi ganda hold SO pada wave batch yang dialokasikan lintas pesanan', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-ATP-BATCH', '20.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '20.00');

    [$orderA, $itemsA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    [$orderB, $itemsB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '6.00']);
    atpHoldForDeliveryItem($company, $branch, $warehouse, $product, $itemsA[0], '4.00');
    atpHoldForDeliveryItem($company, $branch, $warehouse, $product, $itemsB[0], '6.00');

    $wave = atpCreateReleasedWave(
        $user,
        $warehouse,
        [$orderA->id, $orderB->id],
        $binB->id,
        WarehousePickWave::PICKING_MODE_BATCH,
    );

    $reservation = WmsPickReservation::query()->sole();

    expect($reservation->warehouse_pick_wave_id)->toBe($wave->id)
        ->and($reservation->reserved_qty)->toBe('10.0000')
        ->and($reservation->status)->toBe(WmsPickReservation::STATUS_ACTIVE);

    expect(app(AvailableToPromiseCalculator::class)->availableToPromise($company->id, $warehouse->id, $product->id))
        ->toBe(10.0);
});

it('mengabaikan reservasi kedaluwarsa, reservasi WMS released, dan data perusahaan lain', function () {
    [$companyA, $branchA, $userA, $warehouseA, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouseA, 'LOT-ATP-ISOLATION', '15.00');
    wmsPickInbound($warehouseA, $binA, $product, $lot, '15.00');

    atpSalesHold($companyA, $branchA, $warehouseA, $product, '5.00');
    atpSalesHold($companyA, $branchA, $warehouseA, $product, '7.00', [
        'expires_at' => Carbon::now()->subMinute(),
    ]);

    [$orderA] = wmsPickDeliveryOrder($companyA, $branchA, $warehouseA, [$product->id => '4.00']);
    $wave = atpCreateReleasedWave($userA, $warehouseA, [$orderA->id]);
    postJson("/api/warehouse-pick-waves/{$wave->ulid}/cancel")->assertOk();
    expect(WmsPickReservation::query()->sole()->status)->toBe(WmsPickReservation::STATUS_RELEASED);

    $companyB = Company::factory()->create(['is_default' => false]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    atpSeedMovement($companyB, $warehouseA, $product, '99.00');
    atpSalesHold($companyB, $branchB, $warehouseA, $product, '7.00');

    $calculator = app(AvailableToPromiseCalculator::class);

    expect($calculator->availableToPromise($companyA->id, $warehouseA->id, $product->id))->toBe(10.0)
        ->and($calculator->availableToPromise($companyB->id, $warehouseA->id, $product->id))->toBe(92.0);
});

it('menghitung ATP batch untuk semua produk dengan jumlah query tetap tanpa N+1', function () {
    [$company, $branch, , $warehouse] = wmsPickFixture();

    $products = collect(range(1, 3))->map(function (int $index) use ($branch): Product {
        return Product::factory()->create([
            'branch_id' => $branch->id,
            'type' => 'finished_good',
            'tracking_mode' => Product::TRACKING_NONE,
            'status' => 'active',
            'code' => 'ATP-SKU-' . $index . '-' . uniqid(),
        ]);
    });

    atpSeedMovement($company, $warehouse, $products[0], '10.00');
    atpSeedMovement($company, $warehouse, $products[1], '20.00');
    atpSeedMovement($company, $warehouse, $products[2], '30.00');
    atpSalesHold($company, $branch, $warehouse, $products[1], '2.00');

    $calculator = app(AvailableToPromiseCalculator::class);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $single = $calculator->availableToPromise($company->id, $warehouse->id, $products[0]->id);
    $singleQueries = count(DB::getQueryLog());

    DB::flushQueryLog();
    $map = $calculator->availableToPromiseMap(
        $company->id,
        $warehouse->id,
        $products->pluck('id')->all(),
        [$products[1]->id => 1],
    );
    $batchQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($single)->toBe(10.0)
        ->and($map)->toHaveKeys($products->pluck('id')->all())
        ->and($map[$products[0]->id])->toBe(10.0)
        ->and($map[$products[1]->id])->toBe(17.0)
        ->and($map[$products[2]->id])->toBe(30.0)
        ->and($batchQueries)->toBe($singleQueries)
        ->and($batchQueries)->toBeLessThanOrEqual(6);
});

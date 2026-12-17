<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use App\Models\WmsPickReservation;
use App\Services\Wms\WmsPickReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('wms');

it('membuat pre-reservasi stok per tugas saat wave dirilis lalu memenuhinya saat pick penuh', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-RESV-FULL', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated()->json('data.ulid');

    $wave = WarehousePickWave::query()->where('ulid', $waveUlid)->with('tasks')->firstOrFail();
    expect(WmsPickReservation::query()->count())->toBe(0);

    postJson("/api/warehouse-pick-waves/{$waveUlid}/release")->assertOk();

    $reservation = WmsPickReservation::query()->sole();
    $task = $wave->tasks->firstOrFail();

    expect($reservation->company_id)->toBe($company->id)
        ->and($reservation->warehouse_id)->toBe($warehouse->id)
        ->and($reservation->warehouse_bin_id)->toBe($binA->id)
        ->and($reservation->product_id)->toBe($product->id)
        ->and($reservation->product_lot_id)->toBe($lot->id)
        ->and($reservation->warehouse_pick_wave_id)->toBe($wave->id)
        ->and($reservation->warehouse_pick_task_id)->toBe($task->id)
        ->and($reservation->reserved_qty)->toBe('4.0000')
        ->and($reservation->fulfilled_qty)->toBe('0.0000')
        ->and($reservation->status)->toBe(WmsPickReservation::STATUS_ACTIVE)
        ->and($reservation->ulid)->toHaveLength(26)
        ->and($reservation->getRouteKeyName())->toBe('ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/tasks/{$task->ulid}/confirm-pick", [
        'picked_qty' => '4.0000',
    ])->assertOk()->assertJsonPath('data.task.status', 'picked');

    $reservation->refresh();

    expect($reservation->status)->toBe(WmsPickReservation::STATUS_FULFILLED)
        ->and($reservation->fulfilled_qty)->toBe('4.0000')
        ->and($reservation->remainingQty())->toBe('0.0000');
});

it('mengonsumsi sebagian dan melepas sisa reservasi saat short pick', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-RESV-SHORT', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '5.00']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated()->json('data.ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/release")->assertOk();

    $task = WarehousePickTask::query()
        ->where('warehouse_pick_wave_id', WarehousePickWave::query()->where('ulid', $waveUlid)->value('id'))
        ->firstOrFail();

    postJson("/api/warehouse-pick-waves/{$waveUlid}/tasks/{$task->ulid}/confirm-pick", [
        'picked_qty' => '2.5000',
    ])->assertOk()->assertJsonPath('data.task.status', 'short_picked');

    $reservation = WmsPickReservation::query()->sole();

    expect($reservation->status)->toBe(WmsPickReservation::STATUS_RELEASED)
        ->and($reservation->reserved_qty)->toBe('5.0000')
        ->and($reservation->fulfilled_qty)->toBe('2.5000');
});

it('melepas reservasi aktif saat wave dibatalkan', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-RESV-CANCEL', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated()->json('data.ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/release")->assertOk();
    expect(WmsPickReservation::query()->sole()->status)->toBe(WmsPickReservation::STATUS_ACTIVE);

    postJson("/api/warehouse-pick-waves/{$waveUlid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $reservation = WmsPickReservation::query()->sole();

    expect($reservation->status)->toBe(WmsPickReservation::STATUS_RELEASED)
        ->and($reservation->fulfilled_qty)->toBe('0.0000');
});

it('service idempoten saat reserve dan mengonsumsi sebagian lalu melepas sisa wave', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-RESV-SVC', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$orderA->id, $orderB->id],
    ])->assertCreated()->json('data.ulid');

    $wave = WarehousePickWave::query()->where('ulid', $waveUlid)->with('tasks')->firstOrFail();
    $service = app(WmsPickReservationService::class);

    expect($service->reserveForWave($wave))->toHaveCount(2)
        ->and($service->reserveForWave($wave))->toHaveCount(0);

    $firstTask = $wave->tasks->sortBy('id')->firstOrFail();
    $consumed = $service->consumeForTask($firstTask, '1.5000');

    expect($consumed)->not->toBeNull()
        ->and($consumed->status)->toBe(WmsPickReservation::STATUS_RELEASED)
        ->and($consumed->fulfilled_qty)->toBe('1.5000')
        ->and($service->releaseForWave($wave))->toBe(1);

    expect(WmsPickReservation::query()->where('status', WmsPickReservation::STATUS_RELEASED)->count())->toBe(2)
        ->and(WmsPickReservation::query()->where('warehouse_pick_task_id', $firstTask->id)->value('fulfilled_qty'))->toBe('1.5000');
});

it('mengisolasi reservasi antar perusahaan saat consume dan release wave', function () {
    [$companyA, $branchA, $userA, $warehouseA, $binA] = wmsPickFixture();
    $productA = wmsPickProduct();
    $lotA = wmsPickLot($productA, $warehouseA, 'LOT-ISO-A', '10.00');
    wmsPickInbound($warehouseA, $binA, $productA, $lotA, '10.00');
    [$orderA] = wmsPickDeliveryOrder($companyA, $branchA, $warehouseA, [$productA->id => '3.00']);

    $companyB = Company::factory()->create(['is_default' => false]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $userB = wmsPickUser($branchB);
    $warehouseB = wmsPickWarehouse($branchB);
    $zoneB = wmsPickZone($warehouseB);
    $binB = wmsPickBin($zoneB, 'B-ISO-01', 10, 'BC-BISO01');
    $productB = wmsPickProduct();
    $lotB = wmsPickLot($productB, $warehouseB, 'LOT-ISO-B', '10.00');
    wmsPickInbound($warehouseB, $binB, $productB, $lotB, '10.00');
    [$orderB] = wmsPickDeliveryOrder($companyB, $branchB, $warehouseB, [$productB->id => '4.00']);

    Sanctum::actingAs($userA, ['*']);
    $waveA = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouseA->id,
        'delivery_order_ids' => [$orderA->id],
    ])->assertCreated()->json('data.ulid');
    postJson("/api/warehouse-pick-waves/{$waveA}/release")->assertOk();

    Sanctum::actingAs($userB, ['*']);
    $waveB = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouseB->id,
        'delivery_order_ids' => [$orderB->id],
    ])->assertCreated()->json('data.ulid');
    postJson("/api/warehouse-pick-waves/{$waveB}/release")->assertOk();

    $modelA = WarehousePickWave::query()->where('ulid', $waveA)->with('tasks')->firstOrFail();
    $modelB = WarehousePickWave::query()->where('ulid', $waveB)->with('tasks')->firstOrFail();
    $service = app(WmsPickReservationService::class);

    $service->consumeForTask($modelB->tasks->firstOrFail(), '4.0000');

    expect(WmsPickReservation::query()->where('company_id', $companyA->id)->sole()->status)
        ->toBe(WmsPickReservation::STATUS_ACTIVE)
        ->and(WmsPickReservation::query()->where('company_id', $companyB->id)->sole()->status)
        ->toBe(WmsPickReservation::STATUS_FULFILLED);

    expect($service->releaseForWave($modelA))->toBe(1);

    expect(WmsPickReservation::query()->where('company_id', $companyA->id)->sole()->status)
        ->toBe(WmsPickReservation::STATUS_RELEASED)
        ->and(WmsPickReservation::query()->where('company_id', $companyB->id)->sole()->status)
        ->toBe(WmsPickReservation::STATUS_FULFILLED);
});

<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use App\Models\WarehouseZone;
use App\Models\WmsOfflineScanOperation;
use App\Models\WmsPickReservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('wms');

/**
 * @return array{0: WarehousePickWave, 1: WarehousePickTask, 2: WmsPickReservation}
 */
function offlineScanCreateReleasedWave(User $user, Warehouse $warehouse, int $orderId): array
{
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$orderId],
    ])->assertCreated()->json('data.ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/release")->assertOk();

    $wave = WarehousePickWave::query()->where('ulid', $waveUlid)->firstOrFail();
    $task = WarehousePickTask::query()
        ->where('warehouse_pick_wave_id', $wave->id)
        ->firstOrFail();
    $reservation = WmsPickReservation::query()
        ->where('warehouse_pick_task_id', $task->id)
        ->firstOrFail();

    return [$wave, $task, $reservation];
}

function offlineScanDeplete(Warehouse $warehouse, WarehouseBin $bin, Product $product, ProductLot $lot, string $quantity): void
{
    $movement = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_bin_id' => $bin->id,
        'movement_type' => 'sales',
        'quantity_in' => '0.00',
        'quantity_out' => $quantity,
        'balance_after' => '0.00',
        'unit_cost' => '1000.00',
        'average_cost_after' => '1000.00',
        'moved_at' => Carbon::now(),
    ]);

    StockMovementLot::query()->create([
        'stock_movement_id' => $movement->id,
        'product_lot_id' => $lot->id,
        'product_serial_id' => null,
        'quantity' => $quantity,
        'unit_cost' => '1000.00',
    ]);

    $onHand = bcsub((string) $lot->qty_on_hand, $quantity, 2);
    $lot->forceFill(['qty_on_hand' => $onHand])->save();
}

function offlineScanPayload(
    int $warehouseId,
    WarehouseBin $bin,
    Product $product,
    ?ProductLot $lot,
    string $quantity,
    array $overrides = [],
): array {
    return array_merge([
        'client_operation_id' => (string) Str::ulid(),
        'operation_type' => WmsOfflineScanOperation::OPERATION_PICK,
        'warehouse_id' => $warehouseId,
        'warehouse_bin_id' => $bin->id,
        'product_id' => $product->id,
        'product_lot_id' => $lot?->id,
        'quantity' => $quantity,
        'scanned_barcode' => $bin->barcode,
        'scanned_at' => Carbon::now()->toIso8601String(),
    ], $overrides);
}

it('applies an offline pick scan, consumes the picker reservation, and values the movement server-side', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-OFF-PICK', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    [$wave, $task, $reservation] = offlineScanCreateReleasedWave($user, $warehouse, $order->id);

    $clientOperationId = (string) Str::ulid();

    $response = postJson('/api/wms/offline-scans', offlineScanPayload(
        $warehouse->id,
        $binA,
        $product,
        $lot,
        '4.0000',
        [
            'client_operation_id' => $clientOperationId,
            'pick_task_id' => $task->id,
            'unit_cost' => '1.00',
            'cogs_amount' => '1.00',
        ],
    ));

    $response->assertCreated()
        ->assertJsonPath('idempotent_replay', false)
        ->assertJsonPath('data.status', 'applied')
        ->assertJsonPath('data.client_operation_id', $clientOperationId)
        ->assertJsonPath('data.applied_qty', '4.0000')
        ->assertJsonPath('data.unit_cost', '1000.00')
        ->assertJsonPath('data.reservation_status', WmsPickReservation::STATUS_FULFILLED)
        ->assertJsonPath('data.task_status', WarehousePickTask::STATUS_PICKED);

    $operation = WmsOfflineScanOperation::query()->where('client_operation_id', $clientOperationId)->sole();

    expect($operation->status)->toBe(WmsOfflineScanOperation::STATUS_APPLIED)
        ->and($operation->company_id)->toBe($company->id)
        ->and($operation->branch_id)->toBe($branch->id)
        ->and($operation->warehouse_id)->toBe($warehouse->id)
        ->and($operation->warehouse_bin_id)->toBe($binA->id)
        ->and($operation->product_id)->toBe($product->id)
        ->and($operation->product_lot_id)->toBe($lot->id)
        ->and($operation->pick_task_id)->toBe($task->id)
        ->and($operation->reservation_id)->toBe($reservation->id)
        ->and($operation->quantity)->toBe('4.0000')
        ->and($operation->applied_quantity)->toBe('4.0000')
        ->and($operation->performed_by)->toBe($user->id)
        ->and($operation->response_payload)->toBeArray()
        ->and($operation->ulid)->toHaveLength(26)
        ->and($operation->getRouteKeyName())->toBe('ulid');

    $movement = StockMovement::query()->where('movement_type', 'wms_offline_pick')->sole();

    expect($movement->warehouse_bin_id)->toBe($binA->id)
        ->and($movement->product_id)->toBe($product->id)
        ->and($movement->quantity_out)->toBe('4.00')
        ->and($movement->unit_cost)->toBe('1000.00')
        ->and($movement->reference_type)->toBe(WmsOfflineScanOperation::class)
        ->and($movement->reference_id)->toBe($operation->id)
        ->and($movement->balance_after)->toBe('6.00');

    expect($reservation->refresh()->status)->toBe(WmsPickReservation::STATUS_FULFILLED)
        ->and($reservation->fulfilled_qty)->toBe('4.0000')
        ->and($task->refresh()->status)->toBe(WarehousePickTask::STATUS_PICKED)
        ->and($task->picked_qty)->toBe('4.0000')
        ->and($task->picked_by_user_id)->toBe($user->id)
        ->and($wave->refresh()->status)->toBe(WarehousePickWave::STATUS_COMPLETED)
        ->and((string) $lot->refresh()->qty_on_hand)->toBe('6.00');
});

it('replays the same client_operation_id idempotently without duplicating movement or reservation consumption', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-OFF-REPLAY', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    [, $task, $reservation] = offlineScanCreateReleasedWave($user, $warehouse, $order->id);

    $payload = offlineScanPayload($warehouse->id, $binA, $product, $lot, '3.0000', [
        'client_operation_id' => (string) Str::ulid(),
        'target_ulid' => $task->ulid,
    ]);

    $first = postJson('/api/wms/offline-scans', $payload)->assertCreated();
    $operationUlid = $first->json('data.ulid');

    $second = postJson('/api/wms/offline-scans', $payload)
        ->assertOk()
        ->assertJsonPath('idempotent_replay', true)
        ->assertJsonPath('data.idempotent_replay', true)
        ->assertJsonPath('data.ulid', $operationUlid)
        ->assertJsonPath('data.applied_qty', '3.0000');

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and(WmsOfflineScanOperation::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_pick')->count())->toBe(1)
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_pick')->sole()->quantity_out)->toBe('3.00')
        ->and($reservation->refresh()->fulfilled_qty)->toBe('3.0000')
        ->and($reservation->status)->toBe(WmsPickReservation::STATUS_FULFILLED)
        ->and((string) $lot->refresh()->qty_on_hand)->toBe('7.00');
});

it('returns 409 wms.offline_stock_conflict with exact quantities and FEFO alternates excluding other waves holds', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $zone = WarehouseZone::query()->findOrFail($binA->warehouse_zone_id);
    $binC = wmsPickBin($zone, 'C-01-01', 30, 'BC-C0101');
    $binD = wmsPickBin($zone, 'D-01-01', 40, 'BC-D0101');

    $product = wmsPickProduct(['picking_strategy' => Product::PICKING_FEFO]);
    $lotRequested = wmsPickLot($product, $warehouse, 'LOT-OFF-REQ', '5.00', Carbon::today()->addDays(5)->toDateString());
    $lotExcluded = wmsPickLot($product, $warehouse, 'LOT-OFF-RESERVED', '3.00', Carbon::today()->addDays(10)->toDateString());
    $lotSecond = wmsPickLot($product, $warehouse, 'LOT-OFF-SECOND', '4.00', Carbon::today()->addDays(20)->toDateString());
    $lotFirst = wmsPickLot($product, $warehouse, 'LOT-OFF-FIRST', '5.00', Carbon::today()->addDays(30)->toDateString());

    wmsPickInbound($warehouse, $binA, $product, $lotRequested, '5.00');
    wmsPickInbound($warehouse, $binB, $product, $lotExcluded, '3.00');
    wmsPickInbound($warehouse, $binD, $product, $lotSecond, '4.00');
    wmsPickInbound($warehouse, $binC, $product, $lotFirst, '5.00');

    [$ownOrder] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '5.00']);
    [, $ownTask, $ownReservation] = offlineScanCreateReleasedWave($user, $warehouse, $ownOrder->id);

    [$otherOrderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    [, $otherTaskA, $otherReservationA] = offlineScanCreateReleasedWave($user, $warehouse, $otherOrderA->id);

    [$otherOrderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    [, $otherTaskB, $otherReservationB] = offlineScanCreateReleasedWave($user, $warehouse, $otherOrderB->id);

    expect($ownReservation->warehouse_bin_id)->toBe($binA->id)
        ->and($ownReservation->product_lot_id)->toBe($lotRequested->id)
        ->and($otherReservationA->warehouse_bin_id)->toBe($binB->id)
        ->and($otherReservationA->product_lot_id)->toBe($lotExcluded->id)
        ->and($otherReservationB->warehouse_bin_id)->toBe($binD->id)
        ->and($otherReservationB->product_lot_id)->toBe($lotSecond->id);

    offlineScanDeplete($warehouse, $binA, $product, $lotRequested, '3.00');

    $clientOperationId = (string) Str::ulid();
    $response = postJson('/api/wms/offline-scans', offlineScanPayload(
        $warehouse->id,
        $binA,
        $product,
        $lotRequested,
        '5.0000',
        [
            'client_operation_id' => $clientOperationId,
            'pick_task_id' => $ownTask->id,
        ],
    ));

    $response->assertStatus(409)
        ->assertJsonPath('error_code', 'wms.offline_stock_conflict')
        ->assertJsonPath('code', 'wms.offline_stock_conflict')
        ->assertJsonPath('idempotent_replay', false)
        ->assertJsonPath('details.requested_qty', '5.0000')
        ->assertJsonPath('details.available_qty', '2.0000')
        ->assertJsonPath('details.shortfall_qty', '3.0000')
        ->assertJsonPath('details.warehouse_bin_id', $binA->id)
        ->assertJsonPath('details.product_id', $product->id)
        ->assertJsonPath('details.product_lot_id', $lotRequested->id)
        ->assertJsonPath('conflict.available_qty', '2.0000')
        ->assertJsonCount(2, 'details.alternate_bins_lots')
        ->assertJsonPath('details.alternate_bins_lots.0.warehouse_bin_id', $binD->id)
        ->assertJsonPath('details.alternate_bins_lots.0.bin_code', 'D-01-01')
        ->assertJsonPath('details.alternate_bins_lots.0.product_lot_id', $lotSecond->id)
        ->assertJsonPath('details.alternate_bins_lots.0.lot_number', 'LOT-OFF-SECOND')
        ->assertJsonPath('details.alternate_bins_lots.0.expiry_date', Carbon::today()->addDays(20)->toDateString())
        ->assertJsonPath('details.alternate_bins_lots.0.unreserved_available_qty', '2.0000')
        ->assertJsonPath('details.alternate_bins_lots.1.warehouse_bin_id', $binC->id)
        ->assertJsonPath('details.alternate_bins_lots.1.product_lot_id', $lotFirst->id)
        ->assertJsonPath('details.alternate_bins_lots.1.unreserved_available_qty', '5.0000');

    $operation = WmsOfflineScanOperation::query()->where('client_operation_id', $clientOperationId)->sole();

    expect($operation->status)->toBe(WmsOfflineScanOperation::STATUS_CONFLICT)
        ->and($operation->applied_quantity)->toBe('0.0000')
        ->and($operation->response_payload)->toBeArray()
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_pick')->exists())->toBeFalse()
        ->and($ownReservation->refresh()->status)->toBe(WmsPickReservation::STATUS_ACTIVE)
        ->and($ownTask->refresh()->status)->toBe(WarehousePickTask::STATUS_PENDING);

    postJson('/api/wms/offline-scans', offlineScanPayload(
        $warehouse->id,
        $binA,
        $product,
        $lotRequested,
        '5.0000',
        [
            'client_operation_id' => $clientOperationId,
            'pick_task_id' => $ownTask->id,
        ],
    ))
        ->assertStatus(409)
        ->assertJsonPath('idempotent_replay', true)
        ->assertJsonPath('details.available_qty', '2.0000')
        ->assertJsonPath('details.shortfall_qty', '3.0000');

    expect(WmsOfflineScanOperation::query()->count())->toBe(1);
});

it('resolves a conflict with partial_pick by consuming available stock and short-picking the task', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-OFF-PARTIAL', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '5.00']);
    [$wave, $task, $reservation] = offlineScanCreateReleasedWave($user, $warehouse, $order->id);
    offlineScanDeplete($warehouse, $binA, $product, $lot, '3.00');

    $conflictClientId = (string) Str::ulid();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '5.0000', [
        'client_operation_id' => $conflictClientId,
        'pick_task_id' => $task->id,
    ]))->assertStatus(409);

    $resolutionClientId = (string) Str::ulid();

    $response = postJson('/api/wms/offline-scans', [
        'client_operation_id' => $resolutionClientId,
        'supersedes_operation_id' => $conflictClientId,
        'resolution_strategy' => WmsOfflineScanOperation::RESOLUTION_PARTIAL_PICK,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'applied')
        ->assertJsonPath('data.resolution_strategy', WmsOfflineScanOperation::RESOLUTION_PARTIAL_PICK)
        ->assertJsonPath('data.supersedes_operation_id', $conflictClientId)
        ->assertJsonPath('data.requested_qty', '5.0000')
        ->assertJsonPath('data.applied_qty', '2.0000')
        ->assertJsonPath('data.shortfall_qty', '3.0000')
        ->assertJsonPath('data.reservation_status', WmsPickReservation::STATUS_RELEASED)
        ->assertJsonPath('data.reservation_fulfilled_qty', '2.0000')
        ->assertJsonPath('data.task_status', WarehousePickTask::STATUS_SHORT_PICKED)
        ->assertJsonPath('data.task_picked_qty', '2.0000');

    $movement = StockMovement::query()->where('movement_type', 'wms_offline_pick')->sole();

    expect($movement->warehouse_bin_id)->toBe($binA->id)
        ->and($movement->quantity_out)->toBe('2.00')
        ->and($movement->unit_cost)->toBe('1000.00')
        ->and($reservation->refresh()->status)->toBe(WmsPickReservation::STATUS_RELEASED)
        ->and($reservation->fulfilled_qty)->toBe('2.0000')
        ->and($task->refresh()->status)->toBe(WarehousePickTask::STATUS_SHORT_PICKED)
        ->and($task->picked_qty)->toBe('2.0000')
        ->and($wave->refresh()->status)->toBe(WarehousePickWave::STATUS_COMPLETED)
        ->and((string) $lot->refresh()->qty_on_hand)->toBe('0.00')
        ->and(WmsOfflineScanOperation::query()->where('client_operation_id', $resolutionClientId)->value('supersedes_operation_id'))
        ->toBe($conflictClientId)
        ->and(WmsOfflineScanOperation::query()->where('client_operation_id', $resolutionClientId)->value('quantity'))
        ->toBe('5.0000')
        ->and(WmsOfflineScanOperation::query()->where('client_operation_id', $resolutionClientId)->value('applied_quantity'))
        ->toBe('2.0000');
});

it('resolves a conflict with use_alternate by picking the alternate bin/lot and releasing the original reservation', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lotA = wmsPickLot($product, $warehouse, 'LOT-OFF-ORIGINAL', '5.00');
    $lotB = wmsPickLot($product, $warehouse, 'LOT-OFF-ALTERNATE', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lotA, '5.00');
    wmsPickInbound($warehouse, $binB, $product, $lotB, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '5.00']);
    [, $task, $reservation] = offlineScanCreateReleasedWave($user, $warehouse, $order->id);
    offlineScanDeplete($warehouse, $binA, $product, $lotA, '3.00');

    $conflictClientId = (string) Str::ulid();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lotA, '5.0000', [
        'client_operation_id' => $conflictClientId,
        'pick_task_id' => $task->id,
    ]))->assertStatus(409);

    $resolutionClientId = (string) Str::ulid();

    $response = postJson('/api/wms/offline-scans', [
        'client_operation_id' => $resolutionClientId,
        'supersedes_operation_id' => $conflictClientId,
        'resolution_strategy' => WmsOfflineScanOperation::RESOLUTION_USE_ALTERNATE,
        'alternate_warehouse_bin_id' => $binB->id,
        'alternate_product_lot_id' => $lotB->id,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'applied')
        ->assertJsonPath('data.resolution_strategy', WmsOfflineScanOperation::RESOLUTION_USE_ALTERNATE)
        ->assertJsonPath('data.warehouse_bin_id', $binB->id)
        ->assertJsonPath('data.product_lot_id', $lotB->id)
        ->assertJsonPath('data.applied_qty', '5.0000')
        ->assertJsonPath('data.reservation_status', WmsPickReservation::STATUS_RELEASED)
        ->assertJsonPath('data.reservation_fulfilled_qty', '0.0000')
        ->assertJsonPath('data.task_status', WarehousePickTask::STATUS_PICKED);

    $operation = WmsOfflineScanOperation::query()->where('client_operation_id', $resolutionClientId)->sole();
    $movement = StockMovement::query()->where('movement_type', 'wms_offline_pick')->sole();

    expect($operation->warehouse_bin_id)->toBe($binB->id)
        ->and($operation->product_lot_id)->toBe($lotB->id)
        ->and($operation->supersedes_operation_id)->toBe($conflictClientId)
        ->and($movement->warehouse_bin_id)->toBe($binB->id)
        ->and($movement->quantity_out)->toBe('5.00')
        ->and($reservation->refresh()->status)->toBe(WmsPickReservation::STATUS_RELEASED)
        ->and($reservation->fulfilled_qty)->toBe('0.0000')
        ->and($task->refresh()->status)->toBe(WarehousePickTask::STATUS_PICKED)
        ->and($task->picked_qty)->toBe('5.0000')
        ->and((string) $lotA->refresh()->qty_on_hand)->toBe('2.00')
        ->and((string) $lotB->refresh()->qty_on_hand)->toBe('5.00');
});

it('processes batch scans independently and returns per-item statuses and summary', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lotA = wmsPickLot($product, $warehouse, 'LOT-OFF-BATCH-A', '5.00');
    $lotB = wmsPickLot($product, $warehouse, 'LOT-OFF-BATCH-B', '2.00');
    wmsPickInbound($warehouse, $binA, $product, $lotA, '5.00');
    wmsPickInbound($warehouse, $binB, $product, $lotB, '2.00');

    Sanctum::actingAs($user, ['*']);

    $response = postJson('/api/wms/offline-scans/batch', [
        'operations' => [
            offlineScanPayload($warehouse->id, $binA, $product, $lotA, '2.0000'),
            offlineScanPayload($warehouse->id, $binB, $product, $lotB, '4.0000'),
        ],
    ]);

    $response->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonCount(2, 'results')
        ->assertJsonPath('data.0.status', 201)
        ->assertJsonPath('data.0.outcome', 'applied')
        ->assertJsonPath('data.1.status', 409)
        ->assertJsonPath('data.1.outcome', 'conflict')
        ->assertJsonPath('data.1.error_code', 'wms.offline_stock_conflict')
        ->assertJsonPath('data.1.details.available_qty', '2.0000')
        ->assertJsonPath('data.1.details.shortfall_qty', '2.0000')
        ->assertJsonPath('summary.total', 2)
        ->assertJsonPath('summary.applied', 1)
        ->assertJsonPath('summary.conflict', 1);

    expect(StockMovement::query()->where('movement_type', 'wms_offline_pick')->count())->toBe(1)
        ->and((string) $lotA->refresh()->qty_on_hand)->toBe('3.00')
        ->and((string) $lotB->refresh()->qty_on_hand)->toBe('2.00');
});

it('isolates offline scans across companies and branches without mutating foreign stock', function () {
    [$companyA, $branchA, $userA, $warehouseA, $binA] = wmsPickFixture();
    $productA = wmsPickProduct();
    $lotA = wmsPickLot($productA, $warehouseA, 'LOT-OFF-ISO-A', '10.00');
    wmsPickInbound($warehouseA, $binA, $productA, $lotA, '10.00');

    $companyB = Company::factory()->create(['is_default' => false]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $userB = wmsPickUser($branchB);
    $warehouseB = wmsPickWarehouse($branchB);
    $zoneB = wmsPickZone($warehouseB);
    $binB = wmsPickBin($zoneB, 'B-ISO-01', 10, 'BC-BISO01');
    $productB = wmsPickProduct();
    $lotB = wmsPickLot($productB, $warehouseB, 'LOT-OFF-ISO-B', '10.00');
    wmsPickInbound($warehouseB, $binB, $productB, $lotB, '10.00');

    Sanctum::actingAs($userA, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouseB->id, $binB, $productB, $lotB, '2.0000'))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.offline_scan_scope_mismatch');

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouseA->id, $binB, $productA, $lotA, '2.0000'))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.bin_scope_mismatch');

    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
    $warehouseA2 = wmsPickWarehouse($branchA2);
    $zoneA2 = wmsPickZone($warehouseA2);
    $binA2 = wmsPickBin($zoneA2, 'A2-01-01', 10, 'BC-A20101');

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouseA2->id, $binA2, $productA, $lotA, '2.0000'))
        ->assertNotFound();

    expect(StockMovement::query()->where('movement_type', 'wms_offline_pick')->count())->toBe(0)
        ->and(WmsOfflineScanOperation::query()->count())->toBe(0);

    Sanctum::actingAs($userB, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouseA->id, $binA, $productA, $lotA, '2.0000'))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.offline_scan_scope_mismatch');

    expect(StockMovement::query()->where('movement_type', 'wms_offline_pick')->count())->toBe(0);
});

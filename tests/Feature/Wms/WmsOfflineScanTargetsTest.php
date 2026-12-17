<?php

use App\Models\StockMovement;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use App\Models\WmsOfflineScanOperation;
use App\Models\WmsPickReservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('wms');

it('resolves the pick target from every supported identifier', function (string $reference) {
    [
        'warehouse' => $warehouse,
        'binA' => $binA,
        'product' => $product,
        'lot' => $lot,
        'wave' => $wave,
        'task' => $task,
        'reservation' => $reservation,
    ] = offlineScanPickFixture();

    $target = match ($reference) {
        'pick_task_id' => ['pick_task_id' => $task->id],
        'pick_task_id as a numeric string' => ['pick_task_id' => (string) $task->id],
        'pick_task_id as a ULID' => ['pick_task_id' => $task->ulid],
        'pick_task_ulid' => ['pick_task_ulid' => $task->ulid],
        'reservation_id' => ['reservation_id' => $reservation->id],
        'reservation_id as a ULID' => ['reservation_id' => $reservation->ulid],
        'reservation_ulid' => ['reservation_ulid' => $reservation->ulid],
        'target_ulid of the task' => ['target_ulid' => $task->ulid],
        'target_ulid of the reservation' => ['target_ulid' => $reservation->ulid],
        'target_ulid of the wave' => ['target_ulid' => $wave->ulid],
    };

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '4.0000', $target))
        ->assertCreated()
        ->assertJsonPath('data.pick_task_id', $task->id)
        ->assertJsonPath('data.reservation_id', $reservation->id)
        ->assertJsonPath('data.task_status', WarehousePickTask::STATUS_PICKED)
        ->assertJsonPath('data.reservation_status', WmsPickReservation::STATUS_FULFILLED);

    $operation = WmsOfflineScanOperation::query()->sole();

    expect($operation->pick_task_id)->toBe($task->id)
        ->and($operation->reservation_id)->toBe($reservation->id)
        ->and($operation->target_ulid)->not->toBeNull();
})->with([
    'pick_task_id',
    'pick_task_id as a numeric string',
    'pick_task_id as a ULID',
    'pick_task_ulid',
    'reservation_id',
    'reservation_id as a ULID',
    'reservation_ulid',
    'target_ulid of the task',
    'target_ulid of the reservation',
    'target_ulid of the wave',
]);

it('rejects pick target references that do not resolve inside the company', function (string $field, string|int $value) {
    [
        'warehouse' => $warehouse,
        'binA' => $binA,
        'product' => $product,
        'lot' => $lot,
    ] = offlineScanPickFixture();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '4.0000', [
        $field => $value,
    ]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.offline_scan_scope_mismatch');

    expect(WmsOfflineScanOperation::query()->exists())->toBeFalse()
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_pick')->exists())->toBeFalse();
})->with([
    'unknown pick_task_id' => ['pick_task_id', 999999999],
    'unknown pick_task_id as a ULID' => ['pick_task_id', (string) Str::ulid()],
    'unknown pick_task_ulid' => ['pick_task_ulid', (string) Str::ulid()],
    'unknown reservation_id' => ['reservation_id', 999999999],
    'unknown reservation_id as a ULID' => ['reservation_id', (string) Str::ulid()],
    'unknown reservation_ulid' => ['reservation_ulid', (string) Str::ulid()],
    'unknown target_ulid' => ['target_ulid', (string) Str::ulid()],
]);

it('rejects malformed pick task and reservation identifiers', function (string $field) {
    [
        'warehouse' => $warehouse,
        'binA' => $binA,
        'product' => $product,
        'lot' => $lot,
    ] = offlineScanPickFixture();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '4.0000', [
        $field => 'not-an-identifier',
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field]);
})->with(['pick_task_id', 'reservation_id']);

it('rejects pick references that point at different tasks or reservations', function () {
    $fixture = offlineScanPickFixture('20.00', '4.00');
    [
        'warehouse' => $warehouse,
        'binA' => $binA,
        'product' => $product,
        'lot' => $lot,
        'task' => $task,
        'reservation' => $reservation,
    ] = $fixture;
    [, $otherTask, $otherReservation] = offlineScanAddReleasedWave($fixture, '3.00');

    $scan = fn (array $reference) => postJson(
        '/api/wms/offline-scans',
        offlineScanPayload($warehouse->id, $binA, $product, $lot, '3.0000', $reference),
    );

    $scan(['pick_task_id' => $task->id, 'pick_task_ulid' => $otherTask->ulid])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.offline_scan_scope_mismatch');

    $scan(['reservation_id' => $reservation->id, 'reservation_ulid' => $otherReservation->ulid])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.offline_scan_scope_mismatch');

    $scan(['pick_task_id' => $task->id, 'reservation_id' => $otherReservation->id])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.offline_scan_scope_mismatch');

    expect(WmsOfflineScanOperation::query()->exists())->toBeFalse()
        ->and($task->refresh()->status)->toBe(WarehousePickTask::STATUS_PENDING)
        ->and($otherReservation->refresh()->status)->toBe(WmsPickReservation::STATUS_ACTIVE);
});

it('rejects a pick whose product differs from the task or the reservation', function () {
    [
        'warehouse' => $warehouse,
        'binA' => $binA,
        'task' => $task,
        'reservation' => $reservation,
    ] = offlineScanPickFixture();
    [$otherProduct, $otherLot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-OTHER-SKU', '5.00');

    foreach ([['pick_task_id' => $task->id], ['reservation_id' => $reservation->id]] as $reference) {
        postJson(
            '/api/wms/offline-scans',
            offlineScanPayload($warehouse->id, $binA, $otherProduct, $otherLot, '1.0000', $reference),
        )
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'wms.offline_scan_scope_mismatch');
    }

    expect(WmsOfflineScanOperation::query()->exists())->toBeFalse()
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_pick')->exists())->toBeFalse();
});

it('binds the pending task of a scanned wave even at another bin and reports the stock shortfall there', function () {
    [
        'warehouse' => $warehouse,
        'binA' => $binA,
        'binB' => $binB,
        'product' => $product,
        'lot' => $lot,
        'wave' => $wave,
        'task' => $task,
        'reservation' => $reservation,
    ] = offlineScanPickFixture();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binB, $product, $lot, '4.0000', [
        'target_ulid' => $wave->ulid,
    ]))
        ->assertStatus(409)
        ->assertJsonPath('details.warehouse_bin_id', $binB->id)
        ->assertJsonPath('details.available_qty', '0.0000')
        ->assertJsonPath('details.shortfall_qty', '4.0000')
        ->assertJsonCount(1, 'details.alternate_bins_lots')
        ->assertJsonPath('details.alternate_bins_lots.0.warehouse_bin_id', $binA->id)
        ->assertJsonPath('details.alternate_bins_lots.0.unreserved_available_qty', '6.0000');

    $operation = WmsOfflineScanOperation::query()->sole();

    expect($operation->status)->toBe(WmsOfflineScanOperation::STATUS_CONFLICT)
        ->and($operation->pick_task_id)->toBe($task->id)
        ->and($operation->reservation_id)->toBe($reservation->id)
        ->and($operation->target_ulid)->toBe($wave->ulid)
        ->and($task->refresh()->status)->toBe(WarehousePickTask::STATUS_PENDING)
        ->and($reservation->refresh()->status)->toBe(WmsPickReservation::STATUS_ACTIVE)
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_pick')->exists())->toBeFalse();
});

it('refuses picks for over-quantity, closed tasks, and waves that are no longer released', function () {
    [
        'warehouse' => $warehouse,
        'binA' => $binA,
        'product' => $product,
        'lot' => $lot,
        'wave' => $wave,
        'task' => $task,
    ] = offlineScanPickFixture('10.00', '4.00');

    $scan = fn (string $quantity) => postJson(
        '/api/wms/offline-scans',
        offlineScanPayload($warehouse->id, $binA, $product, $lot, $quantity, ['pick_task_id' => $task->id]),
    );

    $scan('6.0000')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_qty_exceeds_requested');

    $task->forceFill(['status' => WarehousePickTask::STATUS_PICKED])->save();

    $scan('4.0000')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_task_not_pending');

    $wave->forceFill(['status' => WarehousePickWave::STATUS_CANCELLED])->save();

    $scan('4.0000')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_wave_not_released');

    expect(WmsOfflineScanOperation::query()->exists())->toBeFalse()
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_pick')->exists())->toBeFalse();
});

it('lets an ad-hoc pick consume only stock that other picking reservations do not hold', function () {
    [
        'warehouse' => $warehouse,
        'binA' => $binA,
        'product' => $product,
        'lot' => $lot,
        'task' => $task,
        'reservation' => $reservation,
    ] = offlineScanPickFixture('10.00', '6.00');

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '5.0000'))
        ->assertStatus(409)
        ->assertJsonPath('details.available_qty', '4.0000')
        ->assertJsonPath('details.shortfall_qty', '1.0000');

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '4.0000'))
        ->assertCreated()
        ->assertJsonPath('data.pick_task_id', null)
        ->assertJsonPath('data.reservation_id', null)
        ->assertJsonPath('data.target_ulid', null)
        ->assertJsonPath('data.reservation_status', null)
        ->assertJsonPath('data.task_status', null);

    expect($reservation->refresh()->status)->toBe(WmsPickReservation::STATUS_ACTIVE)
        ->and($reservation->fulfilled_qty)->toBe('0.0000')
        ->and($task->refresh()->status)->toBe(WarehousePickTask::STATUS_PENDING)
        ->and((string) $lot->refresh()->qty_on_hand)->toBe('6.00')
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_pick')->sole()->quantity_out)->toBe('4.00');
});

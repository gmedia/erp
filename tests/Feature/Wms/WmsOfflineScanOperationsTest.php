<?php

use App\Models\Product;
use App\Models\ProductLot;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\WarehouseZone;
use App\Models\WmsOfflineScanOperation;
use App\Services\Wms\WmsOfflineStockCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('wms');

it('puts away a lot into a bin, reactivates a depleted lot, and values the movement from the lot cost', function () {
    [, , $user, $warehouse, , $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-OFF-PUTAWAY', '0.00');
    $lot->forceFill(['status' => ProductLot::STATUS_DEPLETED])->save();

    Sanctum::actingAs($user, ['*']);

    $clientOperationId = (string) Str::ulid();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binB, $product, $lot, '6.0000', [
        'client_operation_id' => $clientOperationId,
        'operation_type' => WmsOfflineScanOperation::OPERATION_PUTAWAY,
        'scanned_at' => null,
        'scanned_barcode' => null,
        'unit_cost' => '1.00',
    ]))
        ->assertCreated()
        ->assertJsonPath('data.operation_type', 'putaway')
        ->assertJsonPath('data.applied_qty', '6.0000')
        ->assertJsonPath('data.shortfall_qty', '0.0000')
        ->assertJsonPath('data.scanned_barcode', null)
        ->assertJsonPath('data.stock_movement.movement_type', 'wms_offline_putaway')
        ->assertJsonPath('data.stock_movement.quantity_in', '6.00')
        ->assertJsonPath('data.unit_cost', '1000.00')
        ->assertJsonPath('data.reservation_status', null)
        ->assertJsonPath('data.task_status', null);

    $movement = StockMovement::query()->where('movement_type', 'wms_offline_putaway')->sole();
    $lot->refresh();

    expect($movement->warehouse_bin_id)->toBe($binB->id)
        ->and($movement->quantity_in)->toBe('6.00')
        ->and($movement->quantity_out)->toBe('0.00')
        ->and($movement->unit_cost)->toBe('1000.00')
        ->and($movement->balance_after)->toBe('6.00')
        ->and((string) $lot->qty_on_hand)->toBe('6.00')
        ->and($lot->status)->toBe(ProductLot::STATUS_ACTIVE)
        ->and(StockMovementLot::query()->where('stock_movement_id', $movement->id)->sole()->product_lot_id)->toBe($lot->id)
        ->and(WmsOfflineScanOperation::query()->where('client_operation_id', $clientOperationId)->sole()->scanned_at)->not->toBeNull();
});

it('puts away an untracked product at the server-side product cost accepting numeric string identifiers', function () {
    [, , $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct(['tracking_mode' => Product::TRACKING_NONE, 'cost' => '2500.00']);

    Sanctum::actingAs($user, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, null, '3.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_PUTAWAY,
        'warehouse_id' => (string) $warehouse->id,
        'warehouse_bin_id' => (string) $binA->id,
        'product_id' => (string) $product->id,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.product_lot_id', null)
        ->assertJsonPath('data.stock_movement.quantity_in', '3.00')
        ->assertJsonPath('data.unit_cost', '2500.00');

    expect(StockMovement::query()->where('movement_type', 'wms_offline_putaway')->sole()->warehouse_bin_id)->toBe($binA->id)
        ->and(StockMovementLot::query()->count())->toBe(0)
        ->and(app(WmsOfflineStockCalculator::class)->physicalQuantity($warehouse->id, $product->id, $binA->id, null))
        ->toBe('3.0000');
});

it('transfers stock between bins with paired movements and keeps the lot on hand unchanged', function () {
    [, , $user, $warehouse, $binA, $binB] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-XFER', '10.00');

    Sanctum::actingAs($user, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '4.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_BIN_TRANSFER,
        'alternate_warehouse_bin_id' => $binB->id,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.operation_type', 'bin_transfer')
        ->assertJsonPath('data.warehouse_bin_id', $binA->id)
        ->assertJsonPath('data.destination_warehouse_bin_id', $binB->id)
        ->assertJsonPath('data.destination_product_lot_id', $lot->id)
        ->assertJsonCount(2, 'data.stock_movements')
        ->assertJsonPath('data.stock_movements.0.movement_type', 'wms_offline_bin_transfer_out')
        ->assertJsonPath('data.stock_movements.1.movement_type', 'wms_offline_bin_transfer_in');

    $out = StockMovement::query()->where('movement_type', 'wms_offline_bin_transfer_out')->sole();
    $in = StockMovement::query()->where('movement_type', 'wms_offline_bin_transfer_in')->sole();
    $calculator = app(WmsOfflineStockCalculator::class);

    expect($out->warehouse_bin_id)->toBe($binA->id)
        ->and($out->quantity_out)->toBe('4.00')
        ->and($in->warehouse_bin_id)->toBe($binB->id)
        ->and($in->quantity_in)->toBe('4.00')
        ->and($in->unit_cost)->toBe('1000.00')
        ->and((string) $lot->refresh()->qty_on_hand)->toBe('10.00')
        ->and($calculator->physicalQuantity($warehouse->id, $product->id, $binA->id, $lot->id))->toBe('6.0000')
        ->and($calculator->physicalQuantity($warehouse->id, $product->id, $binB->id, $lot->id))->toBe('4.0000');
});

it('does not leave a lot depleted after transferring its entire quantity to another bin', function () {
    [, , $user, $warehouse, $binA, $binB] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-XFER-ALL', '5.00');

    Sanctum::actingAs($user, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '5.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_BIN_TRANSFER,
        'alternate_warehouse_bin_id' => $binB->id,
    ]))->assertCreated();

    $lot->refresh();
    $calculator = app(WmsOfflineStockCalculator::class);

    expect($lot->status)->toBe(ProductLot::STATUS_ACTIVE)
        ->and((string) $lot->qty_on_hand)->toBe('5.00')
        ->and($calculator->physicalQuantity($warehouse->id, $product->id, $binA->id, $lot->id))->toBe('0.0000')
        ->and($calculator->physicalQuantity($warehouse->id, $product->id, $binB->id, $lot->id))->toBe('5.0000');
});

it('transfers stock into a different destination lot of the same product', function () {
    [, , $user, $warehouse, $binA, $binB] = wmsPickFixture();
    [$product, $lotSource] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-XFER-SRC', '10.00');
    $lotTarget = wmsPickLot($product, $warehouse, 'LOT-OFF-XFER-DST', '0.00');

    Sanctum::actingAs($user, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lotSource, '3.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_BIN_TRANSFER,
        'alternate_warehouse_bin_id' => $binB->id,
        'alternate_product_lot_id' => $lotTarget->id,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.product_lot_id', $lotSource->id)
        ->assertJsonPath('data.destination_product_lot_id', $lotTarget->id);

    $calculator = app(WmsOfflineStockCalculator::class);

    expect((string) $lotSource->refresh()->qty_on_hand)->toBe('7.00')
        ->and((string) $lotTarget->refresh()->qty_on_hand)->toBe('3.00')
        ->and($calculator->physicalQuantity($warehouse->id, $product->id, $binA->id, $lotSource->id))->toBe('7.0000')
        ->and($calculator->physicalQuantity($warehouse->id, $product->id, $binB->id, $lotTarget->id))->toBe('3.0000')
        ->and(StockMovementLot::query()->where('product_lot_id', $lotTarget->id)->sole()->quantity)->toBe('3.00');
});

it('reports a stock conflict instead of transferring more than the source bin holds', function () {
    [, , $user, $warehouse, $binA, $binB] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-XFER-SHORT', '3.00');

    Sanctum::actingAs($user, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '5.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_BIN_TRANSFER,
        'alternate_warehouse_bin_id' => $binB->id,
    ]))
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'wms.offline_stock_conflict')
        ->assertJsonPath('details.requested_qty', '5.0000')
        ->assertJsonPath('details.available_qty', '3.0000')
        ->assertJsonPath('details.shortfall_qty', '2.0000')
        ->assertJsonCount(0, 'details.alternate_bins_lots');

    expect(StockMovement::query()->where('movement_type', 'like', 'wms_offline_%')->exists())->toBeFalse()
        ->and(WmsOfflineScanOperation::query()->sole()->status)->toBe(WmsOfflineScanOperation::STATUS_CONFLICT);
});

it('applies a cycle count adjustment and conflicts when the count exceeds the available stock', function () {
    [, , $user, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-COUNT', '10.00');

    Sanctum::actingAs($user, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '3.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_CYCLE_COUNT,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.operation_type', 'cycle_count')
        ->assertJsonPath('data.stock_movement.movement_type', 'wms_offline_cycle_count')
        ->assertJsonPath('data.stock_movement.quantity_out', '3.00');

    expect((string) $lot->refresh()->qty_on_hand)->toBe('7.00');

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '8.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_CYCLE_COUNT,
    ]))
        ->assertStatus(409)
        ->assertJsonPath('details.available_qty', '7.0000')
        ->assertJsonPath('details.shortfall_qty', '1.0000');

    expect(StockMovement::query()->where('movement_type', 'wms_offline_cycle_count')->count())->toBe(1)
        ->and((string) $lot->refresh()->qty_on_hand)->toBe('7.00');
});

it('picks an untracked product from the bin ledger and lists unlotted alternates on a shortfall', function () {
    [, , $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $zone = WarehouseZone::query()->findOrFail($binA->warehouse_zone_id);
    $binC = wmsPickBin($zone, 'C-01-01', 30, 'BC-C0101');
    $binD = wmsPickBin($zone, 'D-01-01', 40, 'BC-D0101');
    $binE = wmsPickBin($zone, 'E-01-01', 50, 'BC-E0101');

    $product = offlineScanPlainStock($warehouse, $binA, '2.00');
    wmsPickUnlotInbound($warehouse, $binC, $product, '5.00');
    wmsPickUnlotInbound($warehouse, $binB, $product, '4.00');
    // Bin D dikosongkan penuh dan bin E nonaktif: keduanya tidak boleh ditawarkan sebagai alternatif.
    wmsPickUnlotInbound($warehouse, $binD, $product, '3.00');
    offlineScanPlainDeplete($warehouse, $binD, $product, '3.00');
    wmsPickUnlotInbound($warehouse, $binE, $product, '6.00');
    $binE->forceFill(['is_active' => false])->save();

    Sanctum::actingAs($user, ['*']);

    $conflictClientId = (string) Str::ulid();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, null, '5.0000', [
        'client_operation_id' => $conflictClientId,
    ]))
        ->assertStatus(409)
        ->assertJsonPath('details.available_qty', '2.0000')
        ->assertJsonPath('details.product_lot_id', null)
        ->assertJsonCount(2, 'details.alternate_bins_lots')
        ->assertJsonPath('details.alternate_bins_lots.0.warehouse_bin_id', $binB->id)
        ->assertJsonPath('details.alternate_bins_lots.0.unreserved_available_qty', '4.0000')
        ->assertJsonPath('details.alternate_bins_lots.0.product_lot_id', null)
        ->assertJsonPath('details.alternate_bins_lots.0.lot_number', null)
        ->assertJsonPath('details.alternate_bins_lots.0.expiry_date', null)
        ->assertJsonPath('details.alternate_bins_lots.1.warehouse_bin_id', $binC->id)
        ->assertJsonPath('details.alternate_bins_lots.1.unreserved_available_qty', '5.0000');

    // Resolusi partial_pick tanpa tugas/reservasi: hanya stok yang tersedia yang diambil.
    postJson('/api/wms/offline-scans', [
        'client_operation_id' => (string) Str::ulid(),
        'supersedes_operation_id' => $conflictClientId,
        'resolution_strategy' => WmsOfflineScanOperation::RESOLUTION_PARTIAL_PICK,
    ])
        ->assertCreated()
        ->assertJsonPath('data.requested_qty', '5.0000')
        ->assertJsonPath('data.applied_qty', '2.0000')
        ->assertJsonPath('data.shortfall_qty', '3.0000')
        ->assertJsonPath('data.product_lot_id', null)
        ->assertJsonPath('data.reservation_status', null)
        ->assertJsonPath('data.task_status', null);

    $movement = StockMovement::query()->where('movement_type', 'wms_offline_pick')->sole();

    expect($movement->warehouse_bin_id)->toBe($binA->id)
        ->and($movement->quantity_out)->toBe('2.00')
        ->and(StockMovementLot::query()->count())->toBe(0)
        ->and(app(WmsOfflineStockCalculator::class)->physicalQuantity($warehouse->id, $product->id, $binA->id, null))
        ->toBe('0.0000');
});

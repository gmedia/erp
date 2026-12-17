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
use App\Models\WmsOfflineScanOperation;
use App\Models\WmsPickReservation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

/**
 * Fixture bersama test sinkronisasi pemindaian RF WMS offline (Track 7C PR2, #1587).
 *
 * Bergantung pada `WmsPickFixtures.php`. Semua helper berawalan `offlineScan` agar tidak
 * bentrok dengan helper test modul lain (Pest memuat fungsi secara global dalam satu proses)
 * dan dimuat dari `tests/Pest.php` agar aman dipakai lintas berkas pada CI ber-shard.
 */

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

/**
 * Pergerakan keluar tanpa lot untuk produk `none`/`serial` (selaras `offlineScanDeplete` untuk produk bertingkat lot).
 */
function offlineScanPlainDeplete(Warehouse $warehouse, WarehouseBin $bin, Product $product, string $quantity): void
{
    StockMovement::factory()->create([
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

/**
 * Stok bertingkat lot: produk baru, satu lot, dan pergerakan masuk di $bin.
 *
 * @param  array<string, mixed>  $productOverrides
 * @return array{0: Product, 1: ProductLot}
 */
function offlineScanLotStock(
    Warehouse $warehouse,
    WarehouseBin $bin,
    string $lotNumber,
    string $quantity,
    array $productOverrides = [],
): array {
    $product = wmsPickProduct($productOverrides);
    $lot = wmsPickLot($product, $warehouse, $lotNumber, $quantity);
    wmsPickInbound($warehouse, $bin, $product, $lot, $quantity);

    return [$product, $lot];
}

/**
 * Stok tanpa pelacakan lot/serial: produk baru dan pergerakan masuk di $bin.
 *
 * @param  array<string, mixed>  $productOverrides
 */
function offlineScanPlainStock(
    Warehouse $warehouse,
    WarehouseBin $bin,
    string $quantity,
    array $productOverrides = [],
): Product {
    $product = wmsPickProduct(array_merge(['tracking_mode' => Product::TRACKING_NONE], $productOverrides));
    wmsPickUnlotInbound($warehouse, $bin, $product, $quantity);

    return $product;
}

/**
 * Gudang berstok lot dengan satu wave rilis: satu tugas picking dan reservasi aktif di bin A.
 *
 * @return array{
 *     company: Company,
 *     branch: Branch,
 *     user: User,
 *     warehouse: Warehouse,
 *     binA: WarehouseBin,
 *     binB: WarehouseBin,
 *     product: Product,
 *     lot: ProductLot,
 *     wave: WarehousePickWave,
 *     task: WarehousePickTask,
 *     reservation: WmsPickReservation
 * }
 */
function offlineScanPickFixture(string $stock = '10.00', string $requested = '4.00'): array
{
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-' . Str::upper(Str::random(6)), $stock);
    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => $requested]);
    [$wave, $task, $reservation] = offlineScanCreateReleasedWave($user, $warehouse, $order->id);

    return [
        'company' => $company,
        'branch' => $branch,
        'user' => $user,
        'warehouse' => $warehouse,
        'binA' => $binA,
        'binB' => $binB,
        'product' => $product,
        'lot' => $lot,
        'wave' => $wave,
        'task' => $task,
        'reservation' => $reservation,
    ];
}

/**
 * Tambah wave rilis berikutnya untuk produk/gudang fixture yang sama.
 *
 * @param  array{company: Company, branch: Branch, user: User, warehouse: Warehouse, product: Product}  $fixture
 * @return array{0: WarehousePickWave, 1: WarehousePickTask, 2: WmsPickReservation}
 */
function offlineScanAddReleasedWave(array $fixture, string $requested): array
{
    [$order] = wmsPickDeliveryOrder(
        $fixture['company'],
        $fixture['branch'],
        $fixture['warehouse'],
        [$fixture['product']->id => $requested],
    );

    return offlineScanCreateReleasedWave($fixture['user'], $fixture['warehouse'], $order->id);
}

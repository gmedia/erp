<?php

use App\Exceptions\ApiErrorException;
use App\Models\DocumentLotAllocation;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\Warehouse;
use App\Services\StockPostingService;
use App\Services\Wms\AllocateStockLotsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('wms');

/**
 * Setiap tes membuat datanya sendiri (mandiri). Tidak bergantung pada data tes lain.
 */

/**
 * Produk ber-tracking di gudang tertentu. `$strategy` menentukan FIFO atau FEFO.
 */
function wmsProduct(string $tracking, string $strategy = Product::PICKING_FIFO): array
{
    $warehouse = Warehouse::factory()->create();
    $product = Product::factory()->create([
        'tracking_mode' => $tracking,
        'picking_strategy' => $strategy,
        'branch_id' => $warehouse->branch_id,
    ]);

    return [$product, $warehouse];
}

/**
 * Movement mentah (tanpa dokumen) untuk menguji kontrak alokasi secara langsung.
 */
function wmsMovement(Product $product, Warehouse $warehouse, float $in, float $out, ?string $movedAt = null): StockMovement
{
    return StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => $in > 0 ? 'goods_receipt' : 'sales',
        'quantity_in' => $in,
        'quantity_out' => $out,
        'unit_cost' => 10,
        'moved_at' => $movedAt ?? now()->subDay()->startOfDay(),
    ]);
}

/**
 * Alokasi inbound/outbound untuk baris dokumen tertentu.
 */
function wmsAllocation(string $itemType, int $itemId, array $attributes): DocumentLotAllocation
{
    return DocumentLotAllocation::query()->create([
        'document_item_type' => $itemType,
        'document_item_id' => $itemId,
        ...$attributes,
    ]);
}

/**
 * Lot yang sudah ada dengan qty tertentu (untuk outbound / FIFO / FEFO).
 */
function wmsLot(Product $product, Warehouse $warehouse, string $lotNumber, float $qty, array $attributes = []): ProductLot
{
    return ProductLot::query()->create([
        'branch_id' => $warehouse->branch_id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => $lotNumber,
        'qty_on_hand' => $qty,
        'qty_reserved' => 0,
        'unit_cost' => 10,
        'status' => ProductLot::STATUS_ACTIVE,
        ...$attributes,
    ]);
}

it('produk tracking none tidak mengubah apa pun: tanpa lot dan tanpa alokasi', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_NONE);
    $movement = wmsMovement($product, $warehouse, 5, 0);

    app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 1);

    expect(ProductLot::query()->count())->toBe(0)
        ->and(StockMovementLot::query()->count())->toBe(0)
        ->and(ProductSerial::query()->count())->toBe(0);
});

it('inbound lot membuat lot baru dan menulis rincian movement', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $movement = wmsMovement($product, $warehouse, 10, 0);

    wmsAllocation('goods_receipt_items', 101, [
        'lot_number' => 'LOT-A',
        'expiry_date' => '2030-01-01',
        'quantity' => 10,
    ]);

    app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 101);

    $lot = ProductLot::query()->where('lot_number', 'LOT-A')->firstOrFail();

    expect((string) $lot->qty_on_hand)->toBe('10.00')
        ->and($lot->status)->toBe(ProductLot::STATUS_ACTIVE)
        ->and(StockMovementLot::query()->where('stock_movement_id', $movement->id)->count())->toBe(1);
});

it('inbound lot menolak bila total alokasi tidak sama dengan quantity_in', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $movement = wmsMovement($product, $warehouse, 10, 0);

    wmsAllocation('goods_receipt_items', 102, ['lot_number' => 'LOT-B', 'quantity' => 4]);

    app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 102);
})->throws(ApiErrorException::class);

it('outbound FIFO memakai lot tertua lebih dulu', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT, Product::PICKING_FIFO);

    $older = wmsLot($product, $warehouse, 'OLD', 5, ['created_at' => now()->subDays(10)]);
    $newer = wmsLot($product, $warehouse, 'NEW', 5, ['created_at' => now()->subDays(1)]);

    $movement = wmsMovement($product, $warehouse, 0, 6);
    app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 201);

    expect((string) $older->fresh()->qty_on_hand)->toBe('0.00')
        ->and($older->fresh()->status)->toBe(ProductLot::STATUS_DEPLETED)
        ->and((string) $newer->fresh()->qty_on_hand)->toBe('4.00');
});

it('outbound FEFO memakai expiry terdekat dan menaruh lot tanpa expiry di belakang', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT, Product::PICKING_FEFO);

    $noExpiry = wmsLot($product, $warehouse, 'NOEXP', 5, ['expiry_date' => null, 'created_at' => now()->subDays(20)]);
    $soon = wmsLot($product, $warehouse, 'SOON', 5, ['expiry_date' => now()->addDays(30), 'created_at' => now()->subDays(1)]);
    $later = wmsLot($product, $warehouse, 'LATER', 5, ['expiry_date' => now()->addDays(300), 'created_at' => now()->subDays(40)]);

    $movement = wmsMovement($product, $warehouse, 0, 4);
    app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 301);

    expect((string) $soon->fresh()->qty_on_hand)->toBe('1.00')
        ->and((string) $later->fresh()->qty_on_hand)->toBe('5.00')
        ->and((string) $noExpiry->fresh()->qty_on_hand)->toBe('5.00');
});

it('outbound menolak lot kedaluwarsa dan lot karantina, tetapi overrideExpired mengizinkan kedaluwarsa', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $expired = wmsLot($product, $warehouse, 'EXP', 5, ['expiry_date' => now()->subDays(5), 'status' => ProductLot::STATUS_EXPIRED]);
    $allocations = wmsAllocation('delivery_order_items', 401, [
        'product_lot_id' => $expired->id,
        'lot_number' => 'EXP',
        'quantity' => 2,
    ]);

    $movement = wmsMovement($product, $warehouse, 0, 2);
    $service = app(AllocateStockLotsService::class);

    expect(fn () => $service->allocateOutbound($movement, $product, 'delivery_order_items', 401))
        ->toThrow(ApiErrorException::class);

    $service->allocateOutbound($movement, $product, 'delivery_order_items', 401, overrideExpired: true);

    expect((string) $expired->fresh()->qty_on_hand)->toBe('3.00')
        ->and($allocations->exists())->toBeTrue();
});

it('outbound menolak lot karantina bila dialokasikan eksplisit', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $quarantine = wmsLot($product, $warehouse, 'QRN', 5, ['status' => ProductLot::STATUS_QUARANTINE]);
    wmsAllocation('delivery_order_items', 501, ['product_lot_id' => $quarantine->id, 'lot_number' => 'QRN', 'quantity' => 1]);

    $movement = wmsMovement($product, $warehouse, 0, 1);

    app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 501);
})->throws(ApiErrorException::class);

it('outbound lot menolak bila stok tidak mencukupi', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    wmsLot($product, $warehouse, 'SMALL', 2);

    $movement = wmsMovement($product, $warehouse, 0, 5);

    app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 601);
})->throws(ApiErrorException::class);

it('inbound serial membuat serial in_stock dan menolak duplikat yang masih in_stock', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    $movement = wmsMovement($product, $warehouse, 2, 0);

    wmsAllocation('goods_receipt_items', 701, ['serial_number' => 'SN-001', 'quantity' => 1]);
    wmsAllocation('goods_receipt_items', 701, ['serial_number' => 'SN-002', 'quantity' => 1]);

    $service = app(AllocateStockLotsService::class);
    $service->recordInbound($movement, $product, 'goods_receipt_items', 701);

    expect(ProductSerial::query()->where('status', ProductSerial::STATUS_IN_STOCK)->count())->toBe(2)
        ->and(StockMovementLot::query()->where('stock_movement_id', $movement->id)->count())->toBe(2);

    $duplicate = wmsMovement($product, $warehouse, 1, 0);
    wmsAllocation('goods_receipt_items', 702, ['serial_number' => 'SN-001', 'quantity' => 1]);

    expect(fn () => $service->recordInbound($duplicate, $product, 'goods_receipt_items', 702))
        ->toThrow(ApiErrorException::class);
});

it('serial menolak kuantitas pecahan', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    $movement = wmsMovement($product, $warehouse, 1.5, 0);

    app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 801);
})->throws(ApiErrorException::class);

it('outbound serial menandai dispatched dan menolak bila serial in_stock kurang', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);

    ProductSerial::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'branch_id' => $warehouse->branch_id,
        'serial_number' => 'OUT-1',
        'status' => ProductSerial::STATUS_IN_STOCK,
    ]);

    $movement = wmsMovement($product, $warehouse, 0, 2);

    expect(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 901))
        ->toThrow(ApiErrorException::class);

    expect(ProductSerial::query()->where('serial_number', 'OUT-1')->value('status'))->toBe(ProductSerial::STATUS_IN_STOCK);
});

it('reversal DO memulihkan lot depleted menjadi active dan serial dispatched menjadi in_stock secara idempoten', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $lot = wmsLot($product, $warehouse, 'REV-LOT', 3);

    $original = wmsMovement($product, $warehouse, 0, 3);
    $service = app(AllocateStockLotsService::class);
    $service->allocateOutbound($original, $product, 'delivery_order_items', 1001);

    expect($lot->fresh()->status)->toBe(ProductLot::STATUS_DEPLETED);

    $reversal = wmsMovement($product, $warehouse, 3, 0);
    $service->reverseForMovement($original, $reversal);
    $service->reverseForMovement($original, $reversal);

    expect((string) $lot->fresh()->qty_on_hand)->toBe('3.00')
        ->and($lot->fresh()->status)->toBe(ProductLot::STATUS_ACTIVE)
        ->and(StockMovementLot::query()->where('stock_movement_id', $reversal->id)->count())->toBe(1);
});

it('reversal DO memulihkan serial dispatched menjadi in_stock', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);

    $serial = ProductSerial::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'branch_id' => $warehouse->branch_id,
        'serial_number' => 'REV-SN-1',
        'status' => ProductSerial::STATUS_IN_STOCK,
    ]);

    $service = app(AllocateStockLotsService::class);
    $original = wmsMovement($product, $warehouse, 0, 1);
    wmsAllocation('delivery_order_items', 1101, ['product_serial_id' => $serial->id, 'serial_number' => 'REV-SN-1', 'quantity' => 1]);
    $service->allocateOutbound($original, $product, 'delivery_order_items', 1101);

    expect($serial->fresh()->status)->toBe(ProductSerial::STATUS_DISPATCHED);

    $reversal = wmsMovement($product, $warehouse, 1, 0);
    $service->reverseForMovement($original, $reversal);

    expect($serial->fresh()->status)->toBe(ProductSerial::STATUS_IN_STOCK);
});

it('reversal inbound menolak bila stok lot sudah terpakai keluar', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $inbound = wmsMovement($product, $warehouse, 5, 0);
    wmsAllocation('goods_receipt_items', 1201, ['lot_number' => 'IN-LOT', 'quantity' => 5]);

    $service = app(AllocateStockLotsService::class);
    $service->recordInbound($inbound, $product, 'goods_receipt_items', 1201);

    // Stok lot sudah keluar sebagian sebelum reversal inbound.
    $lot = ProductLot::query()->where('lot_number', 'IN-LOT')->firstOrFail();
    $lot->forceFill(['qty_on_hand' => 2])->save();

    $reversal = wmsMovement($product, $warehouse, 0, 5);

    expect(fn () => $service->reverseForMovement($inbound, $reversal))
        ->toThrow(ApiErrorException::class);
});

it('StockPostingService: reverseDocument memanggil hook dan memulihkan lot yang dikeluarkan', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $lot = wmsLot($product, $warehouse, 'HOOK-LOT', 4);

    // Movement terposting sungguhan: referensi dokumen DO agar reverseDocument menemukannya.
    $original = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'quantity_in' => 0,
        'quantity_out' => 4,
        'unit_cost' => 10,
        'reference_type' => 'delivery_orders',
        'reference_id' => 1301,
        'source_line_id' => 1301,
        'moved_at' => now()->subDay()->startOfDay(),
    ]);

    wmsAllocation('delivery_order_items', 1301, ['product_lot_id' => $lot->id, 'lot_number' => 'HOOK-LOT', 'quantity' => 4]);
    app(AllocateStockLotsService::class)->allocateOutbound($original, $product, 'delivery_order_items', 1301);

    expect((string) $lot->fresh()->qty_on_hand)->toBe('0.00');

    app(StockPostingService::class)->reverseDocument(
        referenceType: 'delivery_orders',
        referenceId: 1301,
        reversalType: 'sales',
        createdBy: null,
    );

    expect((string) $lot->fresh()->qty_on_hand)->toBe('4.00')
        ->and($lot->fresh()->status)->toBe(ProductLot::STATUS_ACTIVE);
});

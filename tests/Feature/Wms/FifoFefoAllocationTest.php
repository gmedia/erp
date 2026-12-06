<?php

use App\Exceptions\ApiErrorException;
use App\Models\DocumentLotAllocation;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockPostingService;
use App\Services\Wms\AllocateStockLotsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class)->group('wms');

/**
 * Setiap tes membuat datanya sendiri (mandiri). Tidak bergantung pada data tes lain.
 */

/**
 * Produk ber-tracking di gudang tertentu. `$strategy` menentukan FIFO atau FEFO.
 */
function wmsProduct(string $tracking, string $strategy = Product::PICKING_FIFO, ?Warehouse $warehouse = null): array
{
    $warehouse ??= Warehouse::factory()->create();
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
 * `company_id` diambil dari cabang gudang agar FK aman walau `companies.id = 1` tidak ada.
 */
function wmsLot(Product $product, Warehouse $warehouse, string $lotNumber, float $qty, array $attributes = []): ProductLot
{
    return ProductLot::query()->create([
        'branch_id' => $warehouse->branch_id,
        'company_id' => $warehouse->branch?->company_id,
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

/**
 * Serial yang sudah ada di gudang tertentu.
 */
function wmsSerial(Product $product, Warehouse $warehouse, string $serialNumber, string $status = ProductSerial::STATUS_IN_STOCK, array $attributes = []): ProductSerial
{
    return ProductSerial::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'branch_id' => $warehouse->branch_id,
        'company_id' => $warehouse->branch?->company_id,
        'serial_number' => $serialNumber,
        'status' => $status,
        ...$attributes,
    ]);
}

/**
 * Pengguna terautentikasi dengan (atau tanpa) izin `product_lot.override_expired`.
 */
function wmsActingUser(bool $withOverridePermission): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($withOverridePermission) {
        $permission = Permission::query()->firstOrCreate(
            ['name' => 'product_lot.override_expired'],
            ['display_name' => 'Override expired lot'],
        );
        $employee->permissions()->attach($permission->id);
    }

    Auth::setUser($user);

    return $user;
}

/**
 * Menjalankan closure dan mengembalikan exception yang dilempar. Gagal (test merah) bila tidak melempar.
 */
function catchThrowable(Closure $action): Throwable
{
    try {
        $action();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Diharapkan melempar ApiErrorException, tetapi tidak ada exception.');
}

/**
 * Asersi ketat exception domain: harus ApiErrorException dengan status dan error_code yang tepat.
 */
function expectApiError(Closure $action, int $status, string $errorCode): void
{
    $e = catchThrowable($action);

    if (! $e instanceof ApiErrorException) {
        throw new RuntimeException('Diharapkan ApiErrorException, didapat ' . $e::class . ': ' . $e->getMessage());
    }

    expect($e->getStatusCode())->toBe($status)
        ->and($e->errorCode)->toBe($errorCode);
}

/**
 * Snapshot kondisi lot/serial/movement untuk membuktikan tidak ada mutasi parsial.
 *
 * @return array{lots: array<int, string>, serials: array<int, string>, movement_lots: int}
 */
function wmsStateSnapshot(): array
{
    return [
        'lots' => ProductLot::query()->orderBy('id')->get()
            ->mapWithKeys(fn (ProductLot $lot): array => [$lot->id => $lot->qty_on_hand . '|' . $lot->status])
            ->all(),
        'serials' => ProductSerial::query()->orderBy('id')->get()
            ->mapWithKeys(fn (ProductSerial $serial): array => [$serial->id => $serial->status . '|' . $serial->warehouse_id])
            ->all(),
        'movement_lots' => StockMovementLot::query()->count(),
    ];
}

it('produk tracking none tidak mengubah apa pun: tanpa lot dan tanpa alokasi', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_NONE);
    $movement = wmsMovement($product, $warehouse, 5, 0);

    app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 1);

    expect(ProductLot::query()->count())->toBe(0)
        ->and(StockMovementLot::query()->count())->toBe(0)
        ->and(ProductSerial::query()->count())->toBe(0);
});

it('StockPostingService tracking none tetap no-op pada transfer dan retur', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_NONE);
    $movement = wmsMovement($product, $warehouse, 0, 3);

    app(StockPostingService::class)->reverseDocument(
        referenceType: 'delivery_orders',
        referenceId: 99999,
        reversalType: 'sales',
        createdBy: null,
    );

    app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 1);

    expect(StockMovementLot::query()->count())->toBe(0)
        ->and(ProductLot::query()->count())->toBe(0);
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

    expectApiError(fn () => app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 102), 422, 'wms.lot_allocation_required');

    expect(ProductLot::query()->count())->toBe(0);
});

it('inbound lot menolak baris alokasi dengan qty <= 0', function (float $qty) {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $movement = wmsMovement($product, $warehouse, 10, 0);

    wmsAllocation('goods_receipt_items', 103, ['lot_number' => 'LOT-ZERO', 'quantity' => 10]);
    wmsAllocation('goods_receipt_items', 103, ['lot_number' => 'LOT-NEG', 'quantity' => $qty]);

    expectApiError(fn () => app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 103), 422, 'wms.lot_allocation_required');
})->with([0.0, -2.0]);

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

it('outbound menolak lot kedaluwarsa tanpa overrideExpired dengan 422 wms.lot_expired', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $expired = wmsLot($product, $warehouse, 'EXP', 5, ['expiry_date' => now()->subDays(5), 'status' => ProductLot::STATUS_EXPIRED]);
    wmsAllocation('delivery_order_items', 401, [
        'product_lot_id' => $expired->id,
        'lot_number' => 'EXP',
        'quantity' => 2,
    ]);

    $movement = wmsMovement($product, $warehouse, 0, 2);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 401), 422, 'wms.lot_expired');

    expect((string) $expired->fresh()->qty_on_hand)->toBe('5.00')
        ->and(StockMovementLot::query()->count())->toBe(0);
});

it('overrideExpired tanpa izin product_lot.override_expired ditolak 403 dan tidak mengubah stok', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    wmsActingUser(withOverridePermission: false);

    $expired = wmsLot($product, $warehouse, 'EXP-NOPERM', 5, ['expiry_date' => now()->subDays(5), 'status' => ProductLot::STATUS_EXPIRED]);
    wmsAllocation('delivery_order_items', 402, ['product_lot_id' => $expired->id, 'lot_number' => 'EXP-NOPERM', 'quantity' => 2]);

    $movement = wmsMovement($product, $warehouse, 0, 2);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 402, overrideExpired: true), 403, 'wms.override_expired_forbidden');

    expect((string) $expired->fresh()->qty_on_hand)->toBe('5.00');
});

it('overrideExpired dengan izin product_lot.override_expired mengizinkan lot kedaluwarsa', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    wmsActingUser(withOverridePermission: true);

    $expired = wmsLot($product, $warehouse, 'EXP-PERM', 5, ['expiry_date' => now()->subDays(5), 'status' => ProductLot::STATUS_EXPIRED]);
    wmsAllocation('delivery_order_items', 403, ['product_lot_id' => $expired->id, 'lot_number' => 'EXP-PERM', 'quantity' => 2]);

    $movement = wmsMovement($product, $warehouse, 0, 2);
    app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 403, overrideExpired: true);

    expect((string) $expired->fresh()->qty_on_hand)->toBe('3.00');
});

it('outbound menolak lot karantina bila dialokasikan eksplisit dengan 422 wms.lot_quarantined', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $quarantine = wmsLot($product, $warehouse, 'QRN', 5, ['status' => ProductLot::STATUS_QUARANTINE]);
    wmsAllocation('delivery_order_items', 501, ['product_lot_id' => $quarantine->id, 'lot_number' => 'QRN', 'quantity' => 1]);

    $movement = wmsMovement($product, $warehouse, 0, 1);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 501), 422, 'wms.lot_quarantined');
});

it('outbound lot menolak bila stok tidak mencukupi dan tidak mengubah DB sama sekali', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $small = wmsLot($product, $warehouse, 'SMALL', 2);
    $other = wmsLot($product, $warehouse, 'OTHER', 1, ['created_at' => now()->addDay()]);

    $before = wmsStateSnapshot();
    $movement = wmsMovement($product, $warehouse, 0, 5);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 601), 422, 'wms.lot_insufficient');

    // Tidak ada mutasi parsial: qty & status lot tetap, tidak ada rincian movement baru.
    expect((string) $small->fresh()->qty_on_hand)->toBe('2.00')
        ->and((string) $other->fresh()->qty_on_hand)->toBe('1.00')
        ->and(StockMovementLot::query()->count())->toBe(0)
        ->and(wmsStateSnapshot()['lots'])->toBe($before['lots']);
});

it('outbound eksplisit: qty_reserved ikut dihitung (availableQuantity), bukan hanya qty_on_hand', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $lot = wmsLot($product, $warehouse, 'RESV', 5, ['qty_reserved' => 4]);
    wmsAllocation('delivery_order_items', 701, ['product_lot_id' => $lot->id, 'lot_number' => 'RESV', 'quantity' => 2]);

    $movement = wmsMovement($product, $warehouse, 0, 2);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 701), 422, 'wms.lot_insufficient');

    expect((string) $lot->fresh()->qty_on_hand)->toBe('5.00');
});

it('outbound menolak alokasi eksplisit lot milik produk lain dengan 422 wms.lot_insufficient', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    [$otherProduct] = wmsProduct(Product::TRACKING_LOT, Product::PICKING_FIFO, $warehouse);

    $foreignLot = wmsLot($otherProduct, $warehouse, 'FOREIGN', 5);
    wmsAllocation('delivery_order_items', 702, ['product_lot_id' => $foreignLot->id, 'lot_number' => 'FOREIGN', 'quantity' => 1]);

    $movement = wmsMovement($product, $warehouse, 0, 1);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 702), 422, 'wms.lot_insufficient');

    expect((string) $foreignLot->fresh()->qty_on_hand)->toBe('5.00');
});

it('outbound eksplisit menolak total alokasi yang tidak sama dengan quantity_out', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $lot = wmsLot($product, $warehouse, 'MISMATCH', 10);
    wmsAllocation('delivery_order_items', 703, ['product_lot_id' => $lot->id, 'lot_number' => 'MISMATCH', 'quantity' => 3]);

    $movement = wmsMovement($product, $warehouse, 0, 5);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 703), 422, 'wms.lot_allocation_required');

    expect((string) $lot->fresh()->qty_on_hand)->toBe('10.00');
});

it('outbound eksplisit menolak baris dengan qty <= 0', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $lot = wmsLot($product, $warehouse, 'ZEROROW', 10);
    wmsAllocation('delivery_order_items', 704, ['product_lot_id' => $lot->id, 'lot_number' => 'ZEROROW', 'quantity' => 0]);
    wmsAllocation('delivery_order_items', 704, ['product_lot_id' => $lot->id, 'lot_number' => 'ZEROROW', 'quantity' => 2]);

    $movement = wmsMovement($product, $warehouse, 0, 2);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 704), 422, 'wms.lot_allocation_required');
});

it('inbound serial membuat serial in_stock dan menolak duplikat yang masih in_stock', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    $movement = wmsMovement($product, $warehouse, 2, 0);

    wmsAllocation('goods_receipt_items', 801, ['serial_number' => 'SN-001', 'quantity' => 1]);
    wmsAllocation('goods_receipt_items', 801, ['serial_number' => 'SN-002', 'quantity' => 1]);

    $service = app(AllocateStockLotsService::class);
    $service->recordInbound($movement, $product, 'goods_receipt_items', 801);

    expect(ProductSerial::query()->where('status', ProductSerial::STATUS_IN_STOCK)->count())->toBe(2)
        ->and(StockMovementLot::query()->where('stock_movement_id', $movement->id)->count())->toBe(2);

    $duplicate = wmsMovement($product, $warehouse, 1, 0);
    wmsAllocation('goods_receipt_items', 802, ['serial_number' => 'SN-001', 'quantity' => 1]);

    expectApiError(fn () => $service->recordInbound($duplicate, $product, 'goods_receipt_items', 802), 422, 'wms.serial_already_in_stock');
});

it('inbound serial menolak serial duplikat dalam payload yang sama', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    $movement = wmsMovement($product, $warehouse, 2, 0);

    wmsAllocation('goods_receipt_items', 803, ['serial_number' => 'DUP-1', 'quantity' => 1]);
    wmsAllocation('goods_receipt_items', 803, ['serial_number' => 'DUP-1', 'quantity' => 1]);

    expectApiError(fn () => app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 803), 422, 'wms.lot_allocation_required');

    expect(ProductSerial::query()->count())->toBe(0);
});

it('inbound serial menolak serial kosong atau whitespace dan kuantitas baris bukan 1.00', function (string $serial, float $qty) {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    $movement = wmsMovement($product, $warehouse, 1, 0);

    wmsAllocation('goods_receipt_items', 804, ['serial_number' => $serial, 'quantity' => $qty]);

    expectApiError(fn () => app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 804), 422, 'wms.lot_allocation_required');

    expect(ProductSerial::query()->count())->toBe(0);
})->with([
    'kosong' => ['', 1.0],
    'whitespace' => ['   ', 1.0],
    'qty bukan 1' => ['SN-QTY', 2.0],
]);

it('receive serial menolak serial yang berstatus reserved dengan 422', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    wmsSerial($product, $warehouse, 'RSV-1', ProductSerial::STATUS_RESERVED);

    $movement = wmsMovement($product, $warehouse, 1, 0);
    wmsAllocation('goods_receipt_items', 805, ['serial_number' => 'RSV-1', 'quantity' => 1]);

    expectApiError(fn () => app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 805), 422, 'wms.serial_already_in_stock');
});

it('serial menolak kuantitas pecahan dengan 422 wms.serial_quantity_must_be_integer', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    $movement = wmsMovement($product, $warehouse, 1.5, 0);

    expectApiError(fn () => app(AllocateStockLotsService::class)->recordInbound($movement, $product, 'goods_receipt_items', 806), 422, 'wms.serial_quantity_must_be_integer');
});

it('outbound serial menandai dispatched dan menolak bila serial in_stock kurang tanpa mengubah serial', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    $only = wmsSerial($product, $warehouse, 'OUT-1');

    $movement = wmsMovement($product, $warehouse, 0, 2);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 901), 422, 'wms.serial_insufficient');

    expect($only->fresh()->status)->toBe(ProductSerial::STATUS_IN_STOCK)
        ->and(StockMovementLot::query()->count())->toBe(0);
});

it('outbound serial eksplisit menolak serial duplikat dalam alokasi', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    wmsSerial($product, $warehouse, 'DUP-OUT');
    wmsSerial($product, $warehouse, 'DUP-OUT-2');

    wmsAllocation('delivery_order_items', 902, ['serial_number' => 'DUP-OUT', 'quantity' => 1]);
    wmsAllocation('delivery_order_items', 902, ['serial_number' => 'DUP-OUT', 'quantity' => 1]);

    $movement = wmsMovement($product, $warehouse, 0, 2);

    expectApiError(fn () => app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 902), 422, 'wms.lot_allocation_required');

    expect(ProductSerial::query()->where('status', ProductSerial::STATUS_DISPATCHED)->count())->toBe(0);
});

it('reversal DO memulihkan lot depleted menjadi active dan idempoten', function () {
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
    $serial = wmsSerial($product, $warehouse, 'REV-SN-1');

    $service = app(AllocateStockLotsService::class);
    $original = wmsMovement($product, $warehouse, 0, 1);
    wmsAllocation('delivery_order_items', 1101, ['product_serial_id' => $serial->id, 'serial_number' => 'REV-SN-1', 'quantity' => 1]);
    $service->allocateOutbound($original, $product, 'delivery_order_items', 1101);

    expect($serial->fresh()->status)->toBe(ProductSerial::STATUS_DISPATCHED);

    $reversal = wmsMovement($product, $warehouse, 1, 0);
    $service->reverseForMovement($original, $reversal);

    expect($serial->fresh()->status)->toBe(ProductSerial::STATUS_IN_STOCK)
        ->and($serial->fresh()->delivery_order_item_id)->toBeNull();
});

it('reversal serial outbound menolak bila serial sudah in_stock (pemulihan ganda)', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    $serial = wmsSerial($product, $warehouse, 'DBL-SN');

    $service = app(AllocateStockLotsService::class);
    $original = wmsMovement($product, $warehouse, 0, 1);
    wmsAllocation('delivery_order_items', 1102, ['product_serial_id' => $serial->id, 'serial_number' => 'DBL-SN', 'quantity' => 1]);
    $service->allocateOutbound($original, $product, 'delivery_order_items', 1102);

    // Serial sudah dipulihkan manual sebelumnya -> restore kedua harus ditolak.
    // Model diambil ulang dari DB: instance `$serial` masih menyimpan status awal di memori.
    ProductSerial::query()->whereKey($serial->id)->update(['status' => ProductSerial::STATUS_IN_STOCK]);

    $reversal = wmsMovement($product, $warehouse, 1, 0);

    expectApiError(fn () => $service->reverseForMovement($original, $reversal), 422, 'wms.serial_already_in_stock');
});

it('reversal inbound menolak bila stok lot sudah terpakai keluar dengan 422 wms.lot_insufficient', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $inbound = wmsMovement($product, $warehouse, 5, 0);
    wmsAllocation('goods_receipt_items', 1201, ['lot_number' => 'IN-LOT', 'quantity' => 5]);

    $service = app(AllocateStockLotsService::class);
    $service->recordInbound($inbound, $product, 'goods_receipt_items', 1201);

    // Stok lot sudah keluar sebagian sebelum reversal inbound.
    $lot = ProductLot::query()->where('lot_number', 'IN-LOT')->firstOrFail();
    $lot->forceFill(['qty_on_hand' => 2])->save();

    $reversal = wmsMovement($product, $warehouse, 0, 5);

    expectApiError(fn () => $service->reverseForMovement($inbound, $reversal), 422, 'wms.lot_insufficient');

    expect((string) $lot->fresh()->qty_on_hand)->toBe('2.00');
});

it('reversal inbound lot memakai unit_cost movement asal, bukan harga lot saat ini', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $inbound = wmsMovement($product, $warehouse, 4, 0);
    $inbound->forceFill(['unit_cost' => 25])->save();
    wmsAllocation('goods_receipt_items', 1202, ['lot_number' => 'COST-LOT', 'quantity' => 4]);

    $service = app(AllocateStockLotsService::class);
    $service->recordInbound($inbound->fresh(), $product, 'goods_receipt_items', 1202);

    // Harga lot berubah setelah inbound; reversal tetap memakai harga movement asal.
    ProductLot::query()->where('lot_number', 'COST-LOT')->update(['unit_cost' => 999]);

    $reversal = wmsMovement($product, $warehouse, 0, 4);
    $service->reverseForMovement($inbound->fresh(), $reversal);

    expect((string) StockMovementLot::query()->where('stock_movement_id', $reversal->id)->value('unit_cost'))->toBe('25.00');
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

it('transfer: dispatch lalu receive penuh memindahkan lot ke gudang tujuan', function () {
    [$product, $from] = wmsProduct(Product::TRACKING_LOT);
    $to = Warehouse::factory()->create(['branch_id' => $from->branch_id]);
    $lot = wmsLot($product, $from, 'TRF-LOT', 6);

    $transfer = StockTransfer::factory()->create([
        'from_warehouse_id' => $from->id,
        'to_warehouse_id' => $to->id,
        'status' => 'received',
        'transfer_date' => now()->subDay()->toDateString(),
    ]);
    $item = StockTransferItem::factory()->create([
        'stock_transfer_id' => $transfer->id,
        'product_id' => $product->id,
        'quantity' => 4,
        'quantity_received' => 4,
    ]);

    wmsAllocation('stock_transfer_items', $item->id, ['product_lot_id' => $lot->id, 'lot_number' => 'TRF-LOT', 'quantity' => 4]);

    $posting = app(StockPostingService::class);
    $posting->postStockTransferDispatch($transfer->fresh());
    $posting->postStockTransferReceive($transfer->fresh());

    $destination = ProductLot::query()->where('warehouse_id', $to->id)->where('lot_number', 'TRF-LOT')->first();

    expect((string) $lot->fresh()->qty_on_hand)->toBe('2.00')
        ->and($destination)->not->toBeNull()
        ->and((string) $destination->qty_on_hand)->toBe('4.00');
});

it('transfer: partial receive menurunkan lot sesuai quantity_received dari sumber dispatch', function () {
    [$product, $from] = wmsProduct(Product::TRACKING_LOT);
    $to = Warehouse::factory()->create(['branch_id' => $from->branch_id]);
    $lot = wmsLot($product, $from, 'PARTIAL', 10);

    $transfer = StockTransfer::factory()->create([
        'from_warehouse_id' => $from->id,
        'to_warehouse_id' => $to->id,
        'status' => 'received',
        'transfer_date' => now()->subDay()->toDateString(),
    ]);
    $item = StockTransferItem::factory()->create([
        'stock_transfer_id' => $transfer->id,
        'product_id' => $product->id,
        'quantity' => 5,
        'quantity_received' => 3,
    ]);

    wmsAllocation('stock_transfer_items', $item->id, ['product_lot_id' => $lot->id, 'lot_number' => 'PARTIAL', 'quantity' => 5]);

    $posting = app(StockPostingService::class);
    $posting->postStockTransferDispatch($transfer->fresh());
    $posting->postStockTransferReceive($transfer->fresh());

    $destination = ProductLot::query()->where('warehouse_id', $to->id)->where('lot_number', 'PARTIAL')->firstOrFail();

    expect((string) $destination->qty_on_hand)->toBe('3.00');
});

it('transfer: reversal mengembalikan lot ke gudang asal dan mengosongkan gudang tujuan', function () {
    [$product, $from] = wmsProduct(Product::TRACKING_LOT);
    $to = Warehouse::factory()->create(['branch_id' => $from->branch_id]);
    $lot = wmsLot($product, $from, 'BACK-LOT', 4);

    $transfer = StockTransfer::factory()->create([
        'from_warehouse_id' => $from->id,
        'to_warehouse_id' => $to->id,
        'status' => 'received',
        'transfer_date' => now()->subDay()->toDateString(),
    ]);
    $item = StockTransferItem::factory()->create([
        'stock_transfer_id' => $transfer->id,
        'product_id' => $product->id,
        'quantity' => 4,
        'quantity_received' => 4,
    ]);
    wmsAllocation('stock_transfer_items', $item->id, ['product_lot_id' => $lot->id, 'lot_number' => 'BACK-LOT', 'quantity' => 4]);

    $posting = app(StockPostingService::class);
    $posting->postStockTransferDispatch($transfer->fresh());
    $posting->postStockTransferReceive($transfer->fresh());

    $posting->reverseTransfer($transfer->fresh());

    expect((string) $lot->fresh()->qty_on_hand)->toBe('4.00')
        ->and((string) ProductLot::query()->where('warehouse_id', $to->id)->where('lot_number', 'BACK-LOT')->value('qty_on_hand'))->toBe('0.00');
});

it('transfer serial: reversal mengembalikan serial ke gudang asal warehouse_id', function () {
    [$product, $from] = wmsProduct(Product::TRACKING_SERIAL);
    $to = Warehouse::factory()->create(['branch_id' => $from->branch_id]);
    $serial = wmsSerial($product, $from, 'TRF-SN-1');

    $transfer = StockTransfer::factory()->create([
        'from_warehouse_id' => $from->id,
        'to_warehouse_id' => $to->id,
        'status' => 'received',
        'transfer_date' => now()->subDay()->toDateString(),
    ]);
    $item = StockTransferItem::factory()->create([
        'stock_transfer_id' => $transfer->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'quantity_received' => 1,
    ]);
    wmsAllocation('stock_transfer_items', $item->id, ['product_serial_id' => $serial->id, 'serial_number' => 'TRF-SN-1', 'quantity' => 1]);

    $posting = app(StockPostingService::class);
    $posting->postStockTransferDispatch($transfer->fresh());
    $posting->postStockTransferReceive($transfer->fresh());

    expect($serial->fresh()->warehouse_id)->toBe($to->id);

    $posting->reverseTransfer($transfer->fresh());

    expect($serial->fresh()->warehouse_id)->toBe($from->id)
        ->and($serial->fresh()->status)->toBe(ProductSerial::STATUS_IN_STOCK);
});

it('transfer serial: reversal ditolak 422 dan gudang asal tetap utuh bila serial sudah terpakai di gudang tujuan', function () {
    [$product, $from] = wmsProduct(Product::TRACKING_SERIAL);
    $to = Warehouse::factory()->create(['branch_id' => $from->branch_id]);
    $serial = wmsSerial($product, $from, 'TRF-SN-2');

    $transfer = StockTransfer::factory()->create([
        'from_warehouse_id' => $from->id,
        'to_warehouse_id' => $to->id,
        'status' => 'received',
        'transfer_date' => now()->subDay()->toDateString(),
    ]);
    $item = StockTransferItem::factory()->create([
        'stock_transfer_id' => $transfer->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'quantity_received' => 1,
    ]);
    wmsAllocation('stock_transfer_items', $item->id, ['product_serial_id' => $serial->id, 'serial_number' => 'TRF-SN-2', 'quantity' => 1]);

    $posting = app(StockPostingService::class);
    $posting->postStockTransferDispatch($transfer->fresh());
    $posting->postStockTransferReceive($transfer->fresh());

    // Serial dipakai (dispatch) dari gudang tujuan sebelum reversal.
    $serial->forceFill(['status' => ProductSerial::STATUS_DISPATCHED])->save();
    $before = wmsStateSnapshot();

    expectApiError(fn () => $posting->reverseTransfer($transfer->fresh()), 422, 'wms.serial_insufficient');

    // Atomik: tidak ada pembalik yang tertinggal, serial tetap di gudang tujuan.
    expect($serial->fresh()->warehouse_id)->toBe($to->id)
        ->and(wmsStateSnapshot()['movement_lots'])->toBe($before['movement_lots']);
});

it('inbound reversal serial menolak bila serial sudah dipindah ke gudang lain dengan 422', function () {
    [$product, $from] = wmsProduct(Product::TRACKING_SERIAL);
    $other = Warehouse::factory()->create(['branch_id' => $from->branch_id]);

    $inbound = wmsMovement($product, $from, 1, 0);
    wmsAllocation('goods_receipt_items', 1401, ['serial_number' => 'MOVED-SN', 'quantity' => 1]);

    $service = app(AllocateStockLotsService::class);
    $service->recordInbound($inbound, $product, 'goods_receipt_items', 1401);

    // Serial sudah dipindah ke gudang lain setelah inbound (update langsung ke DB).
    ProductSerial::query()->where('serial_number', 'MOVED-SN')->update(['warehouse_id' => $other->id]);

    $reversal = wmsMovement($product, $from, 0, 1);

    expectApiError(fn () => $service->reverseForMovement($inbound, $reversal), 422, 'wms.serial_insufficient');
});

it('sales return serial: dua retur parsial bertahap masing-masing mengembalikan serial sendiri, lalu reversal', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    $first = wmsSerial($product, $warehouse, 'SR-A', ProductSerial::STATUS_DISPATCHED);
    $second = wmsSerial($product, $warehouse, 'SR-B', ProductSerial::STATUS_DISPATCHED);

    $service = app(AllocateStockLotsService::class);

    // Retur parsial pertama: hanya SR-A yang kembali.
    $returnOne = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales_return',
        'quantity_in' => 1,
        'quantity_out' => 0,
        'unit_cost' => 10,
        'reference_type' => 'sales_returns',
        'reference_id' => 1601,
        'source_line_id' => 1601,
        'moved_at' => now()->subDay()->startOfDay(),
    ]);
    wmsAllocation('sales_return_items', 1601, ['product_serial_id' => $first->id, 'serial_number' => 'SR-A', 'quantity' => 1]);
    $service->recordInbound($returnOne, $product, 'sales_return_items', 1601);

    expect($first->fresh()->status)->toBe(ProductSerial::STATUS_IN_STOCK)
        ->and($second->fresh()->status)->toBe(ProductSerial::STATUS_DISPATCHED);

    // Retur parsial kedua: hanya SR-B; SR-A tidak tersentuh oleh retur ini.
    $returnTwo = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales_return',
        'quantity_in' => 1,
        'quantity_out' => 0,
        'unit_cost' => 10,
        'reference_type' => 'sales_returns',
        'reference_id' => 1602,
        'source_line_id' => 1602,
        'moved_at' => now()->subDay()->startOfDay(),
    ]);
    wmsAllocation('sales_return_items', 1602, ['product_serial_id' => $second->id, 'serial_number' => 'SR-B', 'quantity' => 1]);
    $service->recordInbound($returnTwo, $product, 'sales_return_items', 1602);

    expect($first->fresh()->status)->toBe(ProductSerial::STATUS_IN_STOCK)
        ->and($second->fresh()->status)->toBe(ProductSerial::STATUS_IN_STOCK);

    // Reversal retur kedua: SR-B kembali dispatched (retur penjualan), SR-A tetap in_stock.
    $reversal = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales_return_reversal',
        'quantity_in' => 0,
        'quantity_out' => 1,
        'unit_cost' => 10,
        'reference_type' => 'sales_returns',
        'reference_id' => 1602,
        'source_line_id' => 1602,
        'moved_at' => now(),
    ]);
    $service->reverseForMovement($returnTwo, $reversal);

    expect($second->fresh()->status)->toBe(ProductSerial::STATUS_DISPATCHED)
        ->and($first->fresh()->status)->toBe(ProductSerial::STATUS_IN_STOCK);
});

it('sales return serial: menolak serial yang sudah in_stock di gudang asal (retur ganda) dengan 422', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_SERIAL);
    wmsSerial($product, $warehouse, 'SR-DUP', ProductSerial::STATUS_IN_STOCK);

    $return = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales_return',
        'quantity_in' => 1,
        'quantity_out' => 0,
        'unit_cost' => 10,
        'reference_type' => 'sales_returns',
        'reference_id' => 1603,
        'source_line_id' => 1603,
        'moved_at' => now()->subDay()->startOfDay(),
    ]);
    wmsAllocation('sales_return_items', 1603, ['serial_number' => 'SR-DUP', 'quantity' => 1]);

    expectApiError(fn () => app(AllocateStockLotsService::class)->recordInbound($return, $product, 'sales_return_items', 1603), 422, 'wms.serial_already_in_stock');

    expect(StockMovementLot::query()->where('stock_movement_id', $return->id)->count())->toBe(0);
});

it('sales return lot: alokasi retur menulis rincian dan reversal mengembalikan qty lot', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $return = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales_return',
        'quantity_in' => 3,
        'quantity_out' => 0,
        'unit_cost' => 10,
        'reference_type' => 'sales_returns',
        'reference_id' => 1701,
        'source_line_id' => 1701,
        'moved_at' => now()->subDay()->startOfDay(),
    ]);
    wmsAllocation('sales_return_items', 1701, ['lot_number' => 'SRL-1', 'quantity' => 3]);

    $service = app(AllocateStockLotsService::class);
    $service->recordInbound($return, $product, 'sales_return_items', 1701);

    $lot = ProductLot::query()->where('lot_number', 'SRL-1')->firstOrFail();
    expect((string) $lot->qty_on_hand)->toBe('3.00');

    $reversal = wmsMovement($product, $warehouse, 0, 3);
    $service->reverseForMovement($return, $reversal);

    expect((string) $lot->fresh()->qty_on_hand)->toBe('0.00');
});

it('supplier return: outbound lot memakai hook dan reversal memulihkan qty lot', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $lot = wmsLot($product, $warehouse, 'SUP-LOT', 5);

    $supplierReturn = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'supplier_return',
        'quantity_in' => 0,
        'quantity_out' => 2,
        'unit_cost' => 10,
        'reference_type' => 'supplier_returns',
        'reference_id' => 1801,
        'source_line_id' => 1801,
        'moved_at' => now()->subDay()->startOfDay(),
    ]);
    wmsAllocation('supplier_return_items', 1801, ['product_lot_id' => $lot->id, 'lot_number' => 'SUP-LOT', 'quantity' => 2]);

    app(AllocateStockLotsService::class)->allocateOutbound($supplierReturn, $product, 'supplier_return_items', 1801);

    expect((string) $lot->fresh()->qty_on_hand)->toBe('3.00');

    $reversal = wmsMovement($product, $warehouse, 2, 0);
    app(AllocateStockLotsService::class)->reverseForMovement($supplierReturn, $reversal);

    expect((string) $lot->fresh()->qty_on_hand)->toBe('5.00');
});

it('editDocument: pembalik lot dan serial ikut diposting ulang tanpa menggandakan stok', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);
    $lot = wmsLot($product, $warehouse, 'EDIT-LOT', 4);

    $original = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'quantity_in' => 0,
        'quantity_out' => 4,
        'unit_cost' => 10,
        'reference_type' => 'delivery_orders',
        'reference_id' => 1901,
        'source_line_id' => 1901,
        'moved_at' => now()->subDay()->startOfDay(),
    ]);
    wmsAllocation('delivery_order_items', 1901, ['product_lot_id' => $lot->id, 'lot_number' => 'EDIT-LOT', 'quantity' => 4]);
    app(AllocateStockLotsService::class)->allocateOutbound($original, $product, 'delivery_order_items', 1901);

    expect((string) $lot->fresh()->qty_on_hand)->toBe('0.00');

    // Pembalik lalu posting ulang lewat reverseDocument (jalur editDocument memakai mekanisme yang sama).
    app(StockPostingService::class)->reverseDocument(
        referenceType: 'delivery_orders',
        referenceId: 1901,
        reversalType: 'sales',
        createdBy: null,
        trigger: StockPostingService::TRIGGER_EDIT,
    );

    expect((string) $lot->fresh()->qty_on_hand)->toBe('4.00')
        ->and(StockMovementLot::query()->where('stock_movement_id', $original->id)->count())->toBe(1);
});

it('qty_reserved: reversal inbound juga menghormati availableQuantity (on hand - reserved)', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT);

    $inbound = wmsMovement($product, $warehouse, 5, 0);
    wmsAllocation('goods_receipt_items', 2001, ['lot_number' => 'RSV-INB', 'quantity' => 5]);

    $service = app(AllocateStockLotsService::class);
    $service->recordInbound($inbound, $product, 'goods_receipt_items', 2001);

    // on hand 5, tetapi 4 sudah dipesan: available hanya 1.
    ProductLot::query()->where('lot_number', 'RSV-INB')->update(['qty_reserved' => 4]);

    $reversal = wmsMovement($product, $warehouse, 0, 5);

    expectApiError(fn () => $service->reverseForMovement($inbound, $reversal), 422, 'wms.lot_insufficient');
});

it('qty_reserved: picking otomatis melewati lot yang available-nya tidak cukup', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_LOT, Product::PICKING_FIFO);

    $reserved = wmsLot($product, $warehouse, 'PICK-RSV', 5, ['qty_reserved' => 5, 'created_at' => now()->subDays(10)]);
    $free = wmsLot($product, $warehouse, 'PICK-FREE', 5, ['created_at' => now()->subDays(1)]);

    $movement = wmsMovement($product, $warehouse, 0, 3);
    app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 2101);

    expect((string) $reserved->fresh()->qty_on_hand)->toBe('5.00')
        ->and((string) $free->fresh()->qty_on_hand)->toBe('2.00');
});

it('tracking_mode none tidak menambah query lot atau serial saat posting StockPostingService', function () {
    [$product, $warehouse] = wmsProduct(Product::TRACKING_NONE);
    $movement = wmsMovement($product, $warehouse, 0, 1);

    DB::flushQueryLog();
    DB::enableQueryLog();

    app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 2201);

    $queries = collect(DB::getQueryLog())->pluck('query')->filter(
        fn (string $sql): bool => str_contains($sql, 'product_lots') || str_contains($sql, 'product_serials') || str_contains($sql, 'stock_movement_lots'),
    );
    DB::disableQueryLog();

    expect($queries)->toBeEmpty();
});

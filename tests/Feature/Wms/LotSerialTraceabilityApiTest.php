<?php

use App\Models\Branch;
use App\Models\DocumentLotAllocation;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Wms\AllocateStockLotsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('wms');

/**
 * Setiap tes membuat datanya sendiri (mandiri). Tidak bergantung pada data tes lain.
 *
 * @param  list<string>  $extra
 */
function lotSerialUser(?Branch $branch, array $extra = [], array $base = ['product_lot', 'product_serial']): User
{
    return CreatesBranchScopedUser::make($branch?->id, $base, $extra);
}

function lotSerialBranch(): Branch
{
    return Branch::factory()->create();
}

function lotSerialWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create(['branch_id' => $branch->id]);
}

function lotSerialProduct(string $trackingMode = Product::TRACKING_LOT): Product
{
    return Product::factory()->create([
        'unit_id' => Unit::factory()->create()->id,
        'status' => 'active',
        'tracking_mode' => $trackingMode,
        'picking_strategy' => Product::PICKING_FIFO,
    ]);
}

function lotSerialLot(Branch $branch, Warehouse $warehouse, Product $product, array $overrides = []): ProductLot
{
    return ProductLot::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'lot_number' => 'LOT-' . strtoupper(fake()->unique()->bothify('??####')),
        'qty_on_hand' => '100.00',
        'qty_reserved' => '0.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ], $overrides));
}

function lotSerialSerial(Branch $branch, Warehouse $warehouse, Product $product, array $overrides = []): ProductSerial
{
    return ProductSerial::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'serial_number' => 'SN-' . strtoupper(fake()->unique()->bothify('??##########')),
        'status' => ProductSerial::STATUS_IN_STOCK,
    ], $overrides));
}

// ---------------------------------------------------------------------------
// Lot: index, expiring, create, show, update, trace
// ---------------------------------------------------------------------------

test('lot index returns branch-scoped lots with ulid and id', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $own = lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'LOT-OWN-1']);

    $otherBranch = lotSerialBranch();
    lotSerialLot($otherBranch, lotSerialWarehouse($otherBranch), lotSerialProduct(), ['lot_number' => 'LOT-OTHER-1']);

    Sanctum::actingAs(lotSerialUser($branch));

    $response = $this->getJson('/api/product-lots')->assertOk();

    $numbers = collect($response->json('data'))->pluck('lot_number');
    expect($numbers)->toContain('LOT-OWN-1')->not->toContain('LOT-OTHER-1');

    $row = collect($response->json('data'))->firstWhere('lot_number', 'LOT-OWN-1');
    expect($row['ulid'])->toBe($own->ulid)
        ->and($row['id'])->toBe($own->id)
        ->and($row)->toHaveKey('available_quantity');
});

test('lot index filters by search, product, warehouse, and available_only', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();

    lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'FILTER-ALPHA', 'qty_on_hand' => '10.00', 'qty_reserved' => '10.00']);
    lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'FILTER-BETA', 'qty_on_hand' => '10.00', 'qty_reserved' => '0.00']);

    Sanctum::actingAs(lotSerialUser($branch));

    $bySearch = $this->getJson('/api/product-lots?search=FILTER-BETA')->assertOk();
    expect(collect($bySearch->json('data'))->pluck('lot_number')->all())->toBe(['FILTER-BETA']);

    $byProduct = $this->getJson('/api/product-lots?product_id=' . $product->id . '&warehouse_id=' . $warehouse->id)->assertOk();
    expect($byProduct->json('meta.total'))->toBe(2);

    $available = $this->getJson('/api/product-lots?available_only=1')->assertOk();
    expect(collect($available->json('data'))->pluck('lot_number')->all())->toBe(['FILTER-BETA']);
});

test('lot index sorts by whitelist and rejects unknown sort silently', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'SORT-B']);
    lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'SORT-A']);

    Sanctum::actingAs(lotSerialUser($branch));

    $asc = $this->getJson('/api/product-lots?sort=lot_number&direction=asc')->assertOk();
    expect(collect($asc->json('data'))->pluck('lot_number')->take(2)->all())->toBe(['SORT-A', 'SORT-B']);

    $this->getJson('/api/product-lots?sort=branch_id;DROP')->assertOk();
});

test('lot expiring lists active stocked lots within days and excludes depleted', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();

    lotSerialLot($branch, $warehouse, $product, [
        'lot_number' => 'EXP-SOON',
        'expiry_date' => now()->addDays(5)->toDateString(),
    ]);
    lotSerialLot($branch, $warehouse, $product, [
        'lot_number' => 'EXP-FAR',
        'expiry_date' => now()->addDays(400)->toDateString(),
    ]);
    lotSerialLot($branch, $warehouse, $product, [
        'lot_number' => 'EXP-ZERO',
        'expiry_date' => now()->addDays(3)->toDateString(),
        'qty_on_hand' => '0.00',
    ]);

    Sanctum::actingAs(lotSerialUser($branch));

    $response = $this->getJson('/api/product-lots/expiring?days=30')->assertOk();
    expect(collect($response->json('data'))->pluck('lot_number')->all())->toBe(['EXP-SOON']);
});

test('lot expiring excludes already-expired lots when include_expired is false', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();

    lotSerialLot($branch, $warehouse, $product, [
        'lot_number' => 'PAST-LOT',
        'expiry_date' => now()->subDays(2)->toDateString(),
    ]);

    Sanctum::actingAs(lotSerialUser($branch));

    $withExpired = $this->getJson('/api/product-lots/expiring?days=30')->assertOk();
    expect(collect($withExpired->json('data'))->pluck('lot_number')->all())->toContain('PAST-LOT');

    $withoutExpired = $this->getJson('/api/product-lots/expiring?days=30&include_expired=0')->assertOk();
    expect(collect($withoutExpired->json('data'))->pluck('lot_number')->all())->not->toContain('PAST-LOT');
});

test('lot create stores zeroed stock and derives branch and company from the warehouse', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $response = $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'NEW-LOT-001',
        'manufacture_date' => now()->subMonth()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
        'notes' => 'Penerimaan pemasok',
    ])->assertCreated();

    $lot = ProductLot::query()->where('lot_number', 'NEW-LOT-001')->firstOrFail();

    expect($lot->branch_id)->toBe($branch->id)
        ->and($lot->company_id)->toBe(Branch::query()->whereKey($branch->id)->value('company_id'))
        ->and((string) $lot->qty_on_hand)->toBe('0.00')
        ->and((string) $lot->qty_reserved)->toBe('0.00')
        ->and((string) $lot->unit_cost)->toBe('0.00')
        ->and($response->json('data.ulid'))->toBe($lot->ulid);
});

test('lot create takes company_id from the branch, not from a hardcoded company id', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'FK-SAFE-001',
    ])->assertCreated();

    $lot = ProductLot::query()->where('lot_number', 'FK-SAFE-001')->firstOrFail();

    expect($lot->company_id)->toBe(Branch::query()->whereKey($branch->id)->value('company_id'));
});

test('lot create rejects products that are not lot tracked with 422', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct(Product::TRACKING_NONE);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'NOT-TRACKED',
    ])->assertStatus(422);
});

test('lot create rejects a duplicate product warehouse lot number with 422', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'DUP-001']);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'DUP-001',
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.lot_number_duplicate');
});

test('lot create rejects expiry before manufacture date', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'BAD-DATES',
        'manufacture_date' => '2026-06-10',
        'expiry_date' => '2026-06-01',
    ])->assertStatus(422)->assertJsonValidationErrors(['expiry_date']);
});

test('lot create rejects injected system fields and empty required lot_number', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'INJECT-001',
        'qty_on_hand' => 999,
    ])->assertStatus(422)->assertJsonValidationErrors(['qty_on_hand']);

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => null,
    ])->assertStatus(422)->assertJsonValidationErrors(['lot_number']);

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => '',
    ])->assertStatus(422)->assertJsonValidationErrors(['lot_number']);
});

test('lot show and update use the ulid route key and reject the numeric id', function () {
    config(['ulid.numeric_route_fallback' => false]);

    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $lot = lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'SHOW-001']);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.edit']));

    $this->getJson("/api/product-lots/{$lot->ulid}")->assertOk()->assertJsonPath('data.lot_number', 'SHOW-001');
    $this->getJson("/api/product-lots/{$lot->id}")->assertNotFound();

    $this->putJson("/api/product-lots/{$lot->ulid}", ['notes' => 'Diperbarui'])->assertOk()->assertJsonPath('data.notes', 'Diperbarui');
});

test('lot update rejects immutable fields as missing', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $lot = lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'IMMUT-001']);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.edit']));

    $this->putJson("/api/product-lots/{$lot->ulid}", ['lot_number' => 'HACKED'])
        ->assertStatus(422)->assertJsonValidationErrors(['lot_number']);

    $this->putJson("/api/product-lots/{$lot->ulid}", ['qty_on_hand' => 9999])
        ->assertStatus(422)->assertJsonValidationErrors(['qty_on_hand']);

    expect((string) $lot->fresh()->qty_on_hand)->toBe('100.00')
        ->and($lot->fresh()->lot_number)->toBe('IMMUT-001');
});

test('lot partial update validates the effective date pair against stored values', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $lot = lotSerialLot($branch, $warehouse, $product, [
        'manufacture_date' => '2026-03-01',
        'expiry_date' => '2026-12-31',
    ]);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.edit']));

    $this->putJson("/api/product-lots/{$lot->ulid}", ['expiry_date' => '2026-02-01'])
        ->assertStatus(422)->assertJsonValidationErrors(['expiry_date']);
});

test('depleted lot status cannot be changed', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $lot = lotSerialLot($branch, $warehouse, $product, ['status' => ProductLot::STATUS_DEPLETED, 'qty_on_hand' => '0.00']);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.edit']));

    $this->putJson("/api/product-lots/{$lot->ulid}", ['status' => ProductLot::STATUS_QUARANTINE])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.lot_depleted_immutable');
});

test('lot trace returns lot and timeline ordered by movement date', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $lot = lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'TRACE-001']);

    $movement = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '5.00',
        'quantity_out' => 0,
        'balance_after' => '5.00',
        'moved_at' => now()->subDays(2),
    ]);
    StockMovementLot::query()->create([
        'stock_movement_id' => $movement->id,
        'product_lot_id' => $lot->id,
        'quantity' => '5.00',
        'unit_cost' => '0.00',
    ]);

    Sanctum::actingAs(lotSerialUser($branch));

    $response = $this->getJson("/api/product-lots/{$lot->ulid}/trace")->assertOk();

    expect($response->json('data.lot.lot_number'))->toBe('TRACE-001')
        ->and($response->json('data.timeline'))->toHaveCount(1)
        ->and($response->json('data.timeline.0.movement.warehouse.code'))->toBe($warehouse->code);
});

// ---------------------------------------------------------------------------
// Serial: index, show, update, trace
// ---------------------------------------------------------------------------

test('serial index is branch-scoped and exposes ulid', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct(Product::TRACKING_SERIAL);
    $own = lotSerialSerial($branch, $warehouse, $product, ['serial_number' => 'SN-OWN-001']);

    $otherBranch = lotSerialBranch();
    lotSerialSerial($otherBranch, lotSerialWarehouse($otherBranch), lotSerialProduct(Product::TRACKING_SERIAL), ['serial_number' => 'SN-OTHER-001']);

    Sanctum::actingAs(lotSerialUser($branch));

    $response = $this->getJson('/api/product-serials')->assertOk();
    $serials = collect($response->json('data'));

    expect($serials->pluck('serial_number')->all())->toContain('SN-OWN-001')->not->toContain('SN-OTHER-001');
    expect($serials->firstWhere('serial_number', 'SN-OWN-001')['ulid'])->toBe($own->ulid);
});

test('serial show and update use the ulid route key', function () {
    config(['ulid.numeric_route_fallback' => false]);

    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct(Product::TRACKING_SERIAL);
    $serial = lotSerialSerial($branch, $warehouse, $product, ['serial_number' => 'SN-UPD-001']);

    Sanctum::actingAs(lotSerialUser($branch, ['product_serial.edit']));

    $this->getJson("/api/product-serials/{$serial->ulid}")->assertOk()->assertJsonPath('data.serial_number', 'SN-UPD-001');
    $this->getJson("/api/product-serials/{$serial->id}")->assertNotFound();

    $this->putJson("/api/product-serials/{$serial->ulid}", [
        'warranty_end_date' => '2028-01-31',
        'notes' => 'Garansi diperpanjang',
    ])->assertOk()->assertJsonPath('data.notes', 'Garansi diperpanjang');
});

test('serial update rejects immutable and missing identity fields', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct(Product::TRACKING_SERIAL);
    $serial = lotSerialSerial($branch, $warehouse, $product, ['serial_number' => 'SN-IMM-001']);

    Sanctum::actingAs(lotSerialUser($branch, ['product_serial.edit']));

    $this->putJson("/api/product-serials/{$serial->ulid}", ['serial_number' => 'HACKED'])
        ->assertStatus(422)->assertJsonValidationErrors(['serial_number']);

    $this->putJson("/api/product-serials/{$serial->ulid}", ['status' => ProductSerial::STATUS_SCRAPPED])
        ->assertStatus(422)->assertJsonValidationErrors(['status']);

    expect($serial->fresh()->serial_number)->toBe('SN-IMM-001')
        ->and($serial->fresh()->status)->toBe(ProductSerial::STATUS_IN_STOCK);
});

test('serial trace is written by the allocation service across receipt, transfer, and delivery', function () {
    $branch = lotSerialBranch();
    $source = lotSerialWarehouse($branch);
    $destination = lotSerialWarehouse($branch);
    $product = lotSerialProduct(Product::TRACKING_SERIAL);
    $allocator = app(AllocateStockLotsService::class);

    $receipt = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '1.00',
        'quantity_out' => '0.00',
        'unit_cost' => '150.00',
        'balance_after' => '1.00',
        'moved_at' => now()->subDays(3),
    ]);
    DocumentLotAllocation::query()->create([
        'document_item_type' => 'goods_receipt_items',
        'document_item_id' => 9001,
        'serial_number' => 'SN-TRACE-001',
        'quantity' => '1.00',
    ]);
    $allocator->recordInbound($receipt, $product, 'goods_receipt_items', 9001);

    $serial = ProductSerial::query()->where('serial_number', 'SN-TRACE-001')->firstOrFail();

    $transferOut = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => 'transfer_out',
        'quantity_in' => '0.00',
        'quantity_out' => '1.00',
        'unit_cost' => '150.00',
        'balance_after' => '0.00',
        'moved_at' => now()->subDays(2),
    ]);
    $allocator->allocateOutbound($transferOut, $product, 'stock_transfer_items', 9002);

    $transferIn = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $destination->id,
        'movement_type' => 'transfer_in',
        'quantity_in' => '1.00',
        'quantity_out' => '0.00',
        'unit_cost' => '150.00',
        'balance_after' => '1.00',
        'moved_at' => now()->subDay(),
    ]);
    DocumentLotAllocation::query()->create([
        'document_item_type' => 'stock_transfer_items',
        'document_item_id' => 9003,
        'serial_number' => 'SN-TRACE-001',
        'quantity' => '1.00',
    ]);
    $allocator->recordInbound($transferIn, $product, 'stock_transfer_items', 9003);

    Sanctum::actingAs(lotSerialUser($branch));

    $response = $this->getJson("/api/product-serials/{$serial->ulid}/trace")->assertOk();

    expect($response->json('data.serial.serial_number'))->toBe('SN-TRACE-001')
        ->and($response->json('data.timeline'))->toHaveCount(3)
        ->and(collect($response->json('data.timeline'))->pluck('movement.movement_type')->all())
        ->toBe(['goods_receipt', 'transfer_out', 'transfer_in']);
});

// ---------------------------------------------------------------------------
// Barcode lookup
// ---------------------------------------------------------------------------

test('barcode lookup prioritizes serial over lot over product', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'PRIO-CODE']);
    lotSerialSerial($branch, $warehouse, lotSerialProduct(Product::TRACKING_SERIAL), ['serial_number' => 'PRIO-CODE']);

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson('/api/wms/barcode-lookup?code=PRIO-CODE')
        ->assertOk()
        ->assertJsonPath('data.match_type', 'serial');
});

test('barcode lookup returns lot match with available lots for a lot number', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'BAR-LOT-01']);

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson('/api/wms/barcode-lookup?code=BAR-LOT-01')
        ->assertOk()
        ->assertJsonPath('data.match_type', 'lot')
        ->assertJsonCount(1, 'data.lots');
});

test('barcode lookup falls back to product by code and lists available lots', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $product->update(['code' => 'PRD-BARCODE-42', 'branch_id' => null]);
    lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'AVAIL-1']);

    Sanctum::actingAs(lotSerialUser($branch));

    $response = $this->getJson('/api/wms/barcode-lookup?code=PRD-BARCODE-42')->assertOk();

    expect($response->json('data.match_type'))->toBe('product')
        ->and($response->json('data.product.code'))->toBe('PRD-BARCODE-42')
        ->and($response->json('data.available_lots'))->toHaveCount(1);
});

test('barcode lookup does not reveal a product owned by another branch', function () {
    $branch = lotSerialBranch();
    $otherBranch = lotSerialBranch();
    $foreignProduct = lotSerialProduct();
    $foreignProduct->update(['code' => 'PRD-FOREIGN-77', 'branch_id' => $otherBranch->id]);

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson('/api/wms/barcode-lookup?code=PRD-FOREIGN-77')
        ->assertNotFound()
        ->assertJsonPath('error_code', 'wms.barcode_not_found');
});

test('barcode lookup filters by warehouse_id', function () {
    $branch = lotSerialBranch();
    $warehouseA = lotSerialWarehouse($branch);
    $warehouseB = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    lotSerialLot($branch, $warehouseA, $product, ['lot_number' => 'WH-FILTER']);

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson("/api/wms/barcode-lookup?code=WH-FILTER&warehouse_id={$warehouseA->id}")
        ->assertOk()->assertJsonPath('data.match_type', 'lot');

    $this->getJson("/api/wms/barcode-lookup?code=WH-FILTER&warehouse_id={$warehouseB->id}")
        ->assertNotFound()->assertJsonPath('error_code', 'wms.barcode_not_found');
});

test('barcode lookup returns 404 wms.barcode_not_found when nothing matches', function () {
    $branch = lotSerialBranch();

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson('/api/wms/barcode-lookup?code=TIDAK-ADA-999')
        ->assertNotFound()
        ->assertJsonPath('error_code', 'wms.barcode_not_found');
});

test('barcode lookup does not reveal serials or lots of another branch', function () {
    $branch = lotSerialBranch();
    $otherBranch = lotSerialBranch();
    $otherWarehouse = lotSerialWarehouse($otherBranch);
    lotSerialSerial($otherBranch, $otherWarehouse, lotSerialProduct(Product::TRACKING_SERIAL), ['serial_number' => 'SN-FOREIGN-1']);
    lotSerialLot($otherBranch, $otherWarehouse, lotSerialProduct(), ['lot_number' => 'LOT-FOREIGN-1']);

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson('/api/wms/barcode-lookup?code=SN-FOREIGN-1')->assertNotFound();
    $this->getJson('/api/wms/barcode-lookup?code=LOT-FOREIGN-1')->assertNotFound();
});

test('barcode lookup returns 404 for a foreign warehouse_id before validation', function () {
    $branch = lotSerialBranch();
    $otherBranch = lotSerialBranch();
    $foreignWarehouse = lotSerialWarehouse($otherBranch);

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson("/api/wms/barcode-lookup?code=&warehouse_id={$foreignWarehouse->id}")
        ->assertNotFound();
});

test('barcode lookup rejects a missing or blank code with 422', function () {
    $branch = lotSerialBranch();

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson('/api/wms/barcode-lookup')->assertStatus(422)->assertJsonValidationErrors(['code']);
    $this->getJson('/api/wms/barcode-lookup?code=%20%20')->assertStatus(422)->assertJsonValidationErrors(['code']);
});

test('barcode lookup is forbidden without any wms or inventory permission', function () {
    $branch = lotSerialBranch();
    $user = CreatesBranchScopedUser::make($branch->id, ['purchase_request']);

    Sanctum::actingAs($user);

    $this->getJson('/api/wms/barcode-lookup?code=ANY')->assertForbidden();
});

test('barcode lookup accepts any single one of the five wms permissions', function (string $permission) {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'PERM-LOT']);

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, [$permission]));

    $this->getJson('/api/wms/barcode-lookup?code=PERM-LOT')->assertOk();
})->with(['product_lot', 'product_serial', 'stock_monitor', 'goods_receipt', 'delivery_order']);

// ---------------------------------------------------------------------------
// Branch isolation, anti-bypass, and query-param hardening
// ---------------------------------------------------------------------------

test('lot show update and trace return 404 for another branch before validation', function () {
    $branch = lotSerialBranch();
    $otherBranch = lotSerialBranch();
    $lot = lotSerialLot($otherBranch, lotSerialWarehouse($otherBranch), lotSerialProduct(), ['lot_number' => 'FOREIGN-LOT']);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.edit']));

    $this->getJson("/api/product-lots/{$lot->ulid}")->assertNotFound();
    $this->putJson("/api/product-lots/{$lot->ulid}", [])->assertNotFound();
    $this->getJson("/api/product-lots/{$lot->ulid}/trace")->assertNotFound();
});

test('serial show update and trace return 404 for another branch before validation', function () {
    $branch = lotSerialBranch();
    $otherBranch = lotSerialBranch();
    $serial = lotSerialSerial($otherBranch, lotSerialWarehouse($otherBranch), lotSerialProduct(Product::TRACKING_SERIAL));

    Sanctum::actingAs(lotSerialUser($branch, ['product_serial.edit']));

    $this->getJson("/api/product-serials/{$serial->ulid}")->assertNotFound();
    $this->putJson("/api/product-serials/{$serial->ulid}", [])->assertNotFound();
    $this->getJson("/api/product-serials/{$serial->ulid}/trace")->assertNotFound();
});

test('lot create with a foreign warehouse and invalid payload returns 404 not 422', function () {
    $branch = lotSerialBranch();
    $otherBranch = lotSerialBranch();
    $foreignWarehouse = lotSerialWarehouse($otherBranch);
    $product = lotSerialProduct();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $foreignWarehouse->id,
        'lot_number' => '',
    ])->assertNotFound();
});

test('lot create rejects non-positive and non-digit warehouse_id and product_id with 422', function (mixed $value) {
    $branch = lotSerialBranch();
    $product = lotSerialProduct();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $value,
        'lot_number' => 'ANTI-BYPASS',
    ])->assertStatus(422);
})->with([
    'boolean true' => [true],
    'plus-prefixed digits' => ['+2'],
    'decimal string' => ['2.0'],
    'zero' => [0],
    'negative' => [-1],
    'array value' => [[1]],
    'non-digit text' => ['abc'],
]);

test('lot index treats array query parameters as no filter without a 500', function () {
    $branch = lotSerialBranch();

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson('/api/product-lots?search[]=x&branch_id[]=1&product_id[]=1&status[]=active&sort[]=x')
        ->assertOk();
    $this->getJson('/api/wms/barcode-lookup?code[]=x')->assertStatus(422);
});

test('serial index treats array query parameters as no filter without a 500', function () {
    $branch = lotSerialBranch();

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson('/api/product-serials?search[]=x&branch_id[]=1&status[]=in_stock')->assertOk();
});

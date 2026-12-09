<?php

use App\Models\Branch;
use App\Models\Company;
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
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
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
    // Produk global (branch_id null): factory mengisi branch acak, yang akan memicu 404 lintas cabang.
    return Product::factory()->create([
        'unit_id' => Unit::factory()->create()->id,
        'status' => 'active',
        'tracking_mode' => $trackingMode,
        'picking_strategy' => Product::PICKING_FIFO,
        'branch_id' => null,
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
    // Perusahaan dengan ID eksplisit != 1 agar test gagal bila company_id di-hardcode ke 1.
    $company = Company::factory()->create(['id' => 2001]);
    expect($company->id)->toBe(2001);

    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $branchWithoutCompany = Branch::factory()->create(['company_id' => null]);
    $warehouse = lotSerialWarehouse($branch);
    // Produk wajib milik perusahaan aktif (#1181); perusahaan aktif user mengikuti cabangnya (2001).
    $product = lotSerialProduct();
    $product->forceFill(['company_id' => $company->id])->save();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'FK-SAFE-001',
    ])->assertCreated();

    $lot = ProductLot::query()->where('lot_number', 'FK-SAFE-001')->firstOrFail();

    expect($branch->fresh()->company_id)->toBe(2001)
        ->and($branchWithoutCompany->fresh()->company_id)->toBeNull()
        ->and($lot->company_id)->toBe($company->id)
        ->and($lot->company_id)->not->toBe(1);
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
    $this->putJson("/api/product-lots/{$lot->ulid}", ['status' => 'invalid', 'lot_number' => 'HACKED'])
        ->assertNotFound()
        ->assertJsonMissingValidationErrors();
    $this->getJson("/api/product-lots/{$lot->ulid}/trace")->assertNotFound();

    expect($lot->fresh()->lot_number)->toBe('FOREIGN-LOT')
        ->and($lot->fresh()->status)->toBe(ProductLot::STATUS_ACTIVE);
});

test('serial show update and trace return 404 for another branch before validation', function () {
    $branch = lotSerialBranch();
    $otherBranch = lotSerialBranch();
    $serial = lotSerialSerial($otherBranch, lotSerialWarehouse($otherBranch), lotSerialProduct(Product::TRACKING_SERIAL), ['serial_number' => 'SN-FOREIGN-PV']);
    $originalWarranty = $serial->fresh()->warranty_end_date?->toDateString();

    Sanctum::actingAs(lotSerialUser($branch, ['product_serial.edit']));

    $this->getJson("/api/product-serials/{$serial->ulid}")->assertNotFound();
    $this->putJson("/api/product-serials/{$serial->ulid}", ['warranty_end_date' => 'not-a-date', 'serial_number' => 'HACKED'])
        ->assertNotFound()
        ->assertJsonMissingValidationErrors();
    $this->getJson("/api/product-serials/{$serial->ulid}/trace")->assertNotFound();

    expect($serial->fresh()->serial_number)->toBe('SN-FOREIGN-PV')
        ->and($serial->fresh()->warranty_end_date?->toDateString())->toBe($originalWarranty);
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

/**
 * Nilai anti-bypass untuk ID dalam bentuk JSON mentah (bool, float, plus, nol, negatif, array, teks).
 * Nilai disimpan sebagai string JSON agar tipe asli terkirim utuh (`true`, `2.0`, dst.).
 *
 * @return array<string, array{0: string}>
 */
function antiBypassJsonIdValues(): array
{
    return [
        'boolean true' => ['true'],
        'boolean false' => ['false'],
        'float 2.0' => ['2.0'],
        'float 2.5' => ['2.5'],
        'plus-prefixed digits' => ['"+2"'],
        'decimal string' => ['"2.0"'],
        'zero' => ['0'],
        'negative' => ['-1'],
        'single-element array' => ['[1]'],
        'nested array' => ['[[1],[2]]'],
        'non-digit text' => ['"abc"'],
    ];
}

/**
 * Nilai anti-bypass untuk query string nyata (selalu teks), dipakai barcode lookup.
 *
 * @return array<string, array{0: string}>
 */
function antiBypassQueryIdValues(): array
{
    return [
        'boolean true' => ['true'],
        'boolean false' => ['false'],
        'plus-prefixed digits' => ['+2'],
        'decimal string' => ['2.0'],
        'zero' => ['0'],
        'negative' => ['-1'],
        'single-element array' => ['[1]'],
        'nested array' => ['[[1],[2]]'],
        'non-digit text' => ['abc'],
    ];
}

/**
 * POST JSON mentah agar tipe nilai (bool, float, array) tidak diubah oleh encoder PHP.
 */
function postRawJson(TestCase $test, string $uri, string $body): TestResponse
{
    return $test->call('POST', $uri, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], content: $body);
}

test('lot create rejects non-integer warehouse_id with a translated integer error and no oracle', function (string $raw) {
    $branch = lotSerialBranch();
    $product = lotSerialProduct();
    // Gudang foreign benar-benar ada di DB: 422 berasal dari tipe nilai, bukan dari baris yang hilang.
    lotSerialWarehouse(lotSerialBranch());

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $body = sprintf(
        '{"product_id":%d,"warehouse_id":%s,"lot_number":"ANTI-BYPASS"}',
        $product->id,
        $raw,
    );
    $response = postRawJson($this, '/api/product-lots', $body)->assertStatus(422);

    expect($response->json('errors.warehouse_id.0'))->not->toBe('validation.integer')
        ->and($response->json('errors.warehouse_id.0'))->not->toBe('exists')
        ->and(ProductLot::query()->where('lot_number', 'ANTI-BYPASS')->exists())->toBeFalse();
})->with(antiBypassJsonIdValues());

test('lot create rejects non-integer product_id with a translated integer error and no oracle', function (string $raw) {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    // Produk foreign benar-benar ada di DB: 422 berasal dari tipe nilai, bukan dari baris yang hilang.
    lotSerialProduct();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $body = sprintf(
        '{"product_id":%s,"warehouse_id":%d,"lot_number":"ANTI-BYPASS-P"}',
        $raw,
        $warehouse->id,
    );
    $response = postRawJson($this, '/api/product-lots', $body)->assertStatus(422);

    expect($response->json('errors.product_id.0'))->not->toBe('validation.integer')
        ->and($response->json('errors.product_id.0'))->not->toBe('exists')
        ->and(ProductLot::query()->where('lot_number', 'ANTI-BYPASS-P')->exists())->toBeFalse();
})->with(antiBypassJsonIdValues());

test('barcode lookup rejects non-positive and non-digit warehouse_id with 422 and no oracle', function (string $raw) {
    $branch = lotSerialBranch();

    Sanctum::actingAs(lotSerialUser($branch));

    $response = $this->getJson('/api/wms/barcode-lookup?code=ANY&warehouse_id=' . rawurlencode($raw));

    expect($response->status())->toBe(422)
        ->and($response->json('errors.warehouse_id'))->not->toContain('validation.integer');
})->with(antiBypassQueryIdValues());

test('lot create rejects a non-existent product_id with 404 for branch-scoped users and 422 for view_all_branches', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => 999999999,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'NO-PRODUCT',
    ])->assertNotFound();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create', 'view_all_branches']));

    $this->postJson('/api/product-lots', [
        'product_id' => 999999999,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'NO-PRODUCT',
    ])->assertStatus(422)->assertJsonValidationErrors(['product_id']);
});

test('lot create rejects lot_number of 65 characters with 422, not 500', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => str_repeat('L', 65),
    ])->assertStatus(422)->assertJsonValidationErrors(['lot_number']);

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => str_repeat('L', 64),
    ])->assertCreated();
});

test('lot create with a foreign warehouse_id and invalid payload still returns 404 for a private foreign product', function () {
    $branch = lotSerialBranch();
    $otherBranch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $foreignPrivateProduct = lotSerialProduct();
    $foreignPrivateProduct->update(['branch_id' => $otherBranch->id]);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    // Payload sengaja invalid (lot_number kosong): 404 membuktikan pre-validation scope berjalan lebih dulu.
    $this->postJson('/api/product-lots', [
        'product_id' => $foreignPrivateProduct->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => '',
    ])->assertNotFound();

    expect(ProductLot::query()->where('lot_number', '')->exists())->toBeFalse();
});

test('lot create with a warehouse that has no branch returns 422 wms.warehouse_branch_missing', function () {
    $branch = lotSerialBranch();
    $orphanWarehouse = Warehouse::factory()->create(['branch_id' => null]);
    $product = lotSerialProduct();

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.create']));

    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $orphanWarehouse->id,
        'lot_number' => 'NO-BRANCH-WH',
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.warehouse_branch_missing');
});

test('lot and serial endpoints return 403 without their module permission', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $lot = lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'RBAC-LOT']);
    $serial = lotSerialSerial($branch, $warehouse, lotSerialProduct(Product::TRACKING_SERIAL), ['serial_number' => 'SN-RBAC-001']);

    // Pengguna cabang yang sama tetapi tanpa izin product_lot / product_serial.
    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['purchase_request']));

    $this->getJson('/api/product-lots')->assertForbidden();
    $this->postJson('/api/product-lots', [
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'RBAC-NEW',
    ])->assertForbidden();
    $this->getJson("/api/product-lots/{$lot->ulid}")->assertForbidden();
    $this->getJson("/api/product-lots/{$lot->ulid}/trace")->assertForbidden();

    $this->getJson('/api/product-serials')->assertForbidden();
    $this->getJson("/api/product-serials/{$serial->ulid}")->assertForbidden();
    $this->putJson("/api/product-serials/{$serial->ulid}", ['notes' => 'x'])->assertForbidden();
});

test('lot update with null or empty status returns 422', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $lot = lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'STATUS-NULL', 'status' => ProductLot::STATUS_ACTIVE]);

    Sanctum::actingAs(lotSerialUser($branch, ['product_lot.edit']));

    $this->putJson("/api/product-lots/{$lot->ulid}", ['status' => null])
        ->assertStatus(422)->assertJsonValidationErrors(['status']);
    $this->putJson("/api/product-lots/{$lot->ulid}", ['status' => ''])
        ->assertStatus(422)->assertJsonValidationErrors(['status']);

    expect($lot->fresh()->status)->toBe(ProductLot::STATUS_ACTIVE);
});

test('lot trace orders multiple movements by moved_at then id', function () {
    $branch = lotSerialBranch();
    $warehouse = lotSerialWarehouse($branch);
    $product = lotSerialProduct();
    $lot = lotSerialLot($branch, $warehouse, $product, ['lot_number' => 'ORDER-LOT']);

    $sameTime = now()->subDay()->startOfSecond();
    $late = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'transfer_in',
        'quantity_in' => '1.00',
        'quantity_out' => 0,
        'balance_after' => '3.00',
        'moved_at' => now()->subHours(1),
    ]);
    $first = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '1.00',
        'quantity_out' => 0,
        'balance_after' => '1.00',
        'moved_at' => now()->subDays(3),
    ]);
    $tieA = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '1.00',
        'quantity_out' => 0,
        'balance_after' => '2.00',
        'moved_at' => $sameTime,
    ]);
    $tieB = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '1.00',
        'quantity_out' => 0,
        'balance_after' => '3.00',
        'moved_at' => $sameTime,
    ]);

    // Urutan insert sengaja diacak terhadap moved_at agar ORDER BY benar-benar diuji.
    // Untuk moved_at yang sama, id baris pivot mengikuti urutan insert: tieB dulu, lalu tieA.
    foreach ([$late, $tieB, $first, $tieA] as $movement) {
        StockMovementLot::query()->create([
            'stock_movement_id' => $movement->id,
            'product_lot_id' => $lot->id,
            'quantity' => '1.00',
            'unit_cost' => '0.00',
        ]);
    }

    Sanctum::actingAs(lotSerialUser($branch));

    $timeline = collect($this->getJson("/api/product-lots/{$lot->ulid}/trace")->assertOk()->json('data.timeline'));

    expect($timeline->pluck('stock_movement_id')->all())
        ->toBe([$first->id, $tieB->id, $tieA->id, $late->id]);
});

test('product-lots expiring accepts array params and isolates branches', function () {
    $branch = lotSerialBranch();
    $otherBranch = lotSerialBranch();
    $product = lotSerialProduct();

    lotSerialLot($branch, lotSerialWarehouse($branch), $product, [
        'lot_number' => 'EXP-OWN',
        'expiry_date' => now()->addDays(5)->toDateString(),
    ]);
    lotSerialLot($otherBranch, lotSerialWarehouse($otherBranch), lotSerialProduct(), [
        'lot_number' => 'EXP-OTHER',
        'expiry_date' => now()->addDays(5)->toDateString(),
    ]);

    Sanctum::actingAs(lotSerialUser($branch));

    $this->getJson('/api/product-lots/expiring?days[]=7&product_id[]=1&warehouse_id[]=1&include_expired[]=1')
        ->assertOk();

    $numbers = collect($this->getJson('/api/product-lots/expiring?days=30')->assertOk()->json('data'))->pluck('lot_number');

    expect($numbers)->toContain('EXP-OWN')->not->toContain('EXP-OTHER');
});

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

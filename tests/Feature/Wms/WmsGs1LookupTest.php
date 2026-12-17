<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehouseZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('wms');

/**
 * @return array{0: Company, 1: Branch}
 */
function gs1LookupCompanyBranch(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function gs1LookupWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create(['branch_id' => $branch->id]);
}

function gs1LookupProduct(Company $company, ?Branch $branch, string $code, string $trackingMode = Product::TRACKING_LOT): Product
{
    return Product::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'code' => $code,
        'name' => 'Produk GS1 ' . $code,
        'tracking_mode' => $trackingMode,
        'picking_strategy' => Product::PICKING_FIFO,
        'status' => 'active',
    ]);
}

function gs1LookupLot(
    Branch $branch,
    Warehouse $warehouse,
    Product $product,
    string $lotNumber,
    string $expiryDate = '2027-02-28',
): ProductLot {
    return ProductLot::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'lot_number' => $lotNumber,
        'expiry_date' => $expiryDate,
        'qty_on_hand' => '100.00',
        'qty_reserved' => '0.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);
}

function gs1LookupBin(Warehouse $warehouse, string $code, string $barcode): WarehouseBin
{
    $zone = WarehouseZone::query()->create([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'code' => 'Z-' . strtoupper(fake()->unique()->bothify('??##')),
        'name' => 'Zona GS1',
        'zone_type' => 'storage',
        'temperature_class' => 'ambient',
        'is_active' => true,
    ]);

    return WarehouseBin::query()->create([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'warehouse_zone_id' => $zone->id,
        'code' => $code,
        'barcode' => $barcode,
        'bin_type' => 'storage',
        'pick_sequence' => 1,
        'is_pickable' => true,
        'is_putaway_allowed' => true,
        'is_active' => true,
    ]);
}

test('barcode lookup accepts a 255 character code and rejects 256 characters', function () {
    [, $branch] = gs1LookupCompanyBranch();
    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['product_lot']));

    $this->getJson('/api/wms/barcode-lookup?code=' . str_repeat('A', 255))
        ->assertNotFound()
        ->assertJsonPath('error_code', 'wms.barcode_not_found');

    $this->getJson('/api/wms/barcode-lookup?code=' . str_repeat('A', 256))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['code']);
});

test('barcode lookup parses raw GS1-128 and resolves lot scoped to the active company', function () {
    [$companyA, $branchA] = gs1LookupCompanyBranch();
    [$companyB, $branchB] = gs1LookupCompanyBranch();
    $warehouseA = gs1LookupWarehouse($branchA);
    $warehouseB = gs1LookupWarehouse($branchB);
    $productA = gs1LookupProduct($companyA, null, '08991234567891');
    $productB = gs1LookupProduct($companyB, null, '08991234567892');
    $lotA = gs1LookupLot($branchA, $warehouseA, $productA, 'LOT-26A');
    gs1LookupLot($branchB, $warehouseB, $productB, 'LOT-26A');

    Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, ['product_lot']));

    $code = ']C101089912345678911727020010LOT-26A';

    $this->getJson('/api/wms/barcode-lookup?code=' . rawurlencode($code))
        ->assertOk()
        ->assertJsonPath('data.match_type', 'lot')
        ->assertJsonPath('data.gs1.valid', true)
        ->assertJsonPath('data.gs1.symbology', ']C1')
        ->assertJsonPath('data.gs1.gtin', '08991234567891')
        ->assertJsonPath('data.gs1.gtin_13', '8991234567891')
        ->assertJsonPath('data.gs1.lot_number', 'LOT-26A')
        ->assertJsonPath('data.gs1.expiry_date', '2027-02-28')
        ->assertJsonPath('data.product.id', $productA->id)
        ->assertJsonCount(1, 'data.lots')
        ->assertJsonPath('data.lots.0.ulid', $lotA->ulid);
});

test('barcode lookup resolves product by EAN-13 when GS1 GTIN-14 has a leading zero', function () {
    [$company, $branch] = gs1LookupCompanyBranch();
    $product = gs1LookupProduct($company, null, '8991234567891');

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['product_lot']));

    $this->getJson('/api/wms/barcode-lookup?code=' . rawurlencode('(01)08991234567891'))
        ->assertOk()
        ->assertJsonPath('data.match_type', 'product')
        ->assertJsonPath('data.product.id', $product->id)
        ->assertJsonPath('data.gs1.gtin', '08991234567891')
        ->assertJsonPath('data.gs1.gtin_13', '8991234567891');
});

test('barcode lookup resolves GS1 serial number when present', function () {
    [$company, $branch] = gs1LookupCompanyBranch();
    $warehouse = gs1LookupWarehouse($branch);
    $product = gs1LookupProduct($company, null, '08991234567891', Product::TRACKING_SERIAL);
    $serial = ProductSerial::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'serial_number' => 'SER12345',
        'status' => ProductSerial::STATUS_IN_STOCK,
    ]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['product_serial']));

    $this->getJson('/api/wms/barcode-lookup?code=' . rawurlencode(']C1010899123456789121SER12345'))
        ->assertOk()
        ->assertJsonPath('data.match_type', 'serial')
        ->assertJsonPath('data.serial.ulid', $serial->ulid)
        ->assertJsonPath('data.gs1.serial_number', 'SER12345');
});

test('barcode lookup keeps plain SKU, lot, and bin barcodes working', function () {
    [$company, $branch] = gs1LookupCompanyBranch();
    $warehouse = gs1LookupWarehouse($branch);
    $product = gs1LookupProduct($company, null, 'SKU-PLAIN-1');
    $lot = gs1LookupLot($branch, $warehouse, $product, 'PLAIN-LOT-1');
    $bin = gs1LookupBin($warehouse, 'B-01-01', 'BIN-BARCODE-01');

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['product_lot']));

    $this->getJson('/api/wms/barcode-lookup?code=SKU-PLAIN-1')
        ->assertOk()
        ->assertJsonPath('data.match_type', 'product')
        ->assertJsonPath('data.product.id', $product->id)
        ->assertJsonPath('data.gs1', null);

    $this->getJson('/api/wms/barcode-lookup?code=PLAIN-LOT-1')
        ->assertOk()
        ->assertJsonPath('data.match_type', 'lot')
        ->assertJsonPath('data.lots.0.ulid', $lot->ulid)
        ->assertJsonPath('data.gs1', null);

    $this->getJson('/api/wms/barcode-lookup?code=BIN-BARCODE-01')
        ->assertOk()
        ->assertJsonPath('data.match_type', 'bin')
        ->assertJsonPath('data.bin.ulid', $bin->ulid)
        ->assertJsonPath('data.gs1', null);
});

test('barcode lookup rejects a GS1 barcode with an invalid GTIN check digit', function () {
    [$company, $branch] = gs1LookupCompanyBranch();
    $warehouse = gs1LookupWarehouse($branch);
    $product = gs1LookupProduct($company, null, '08991234567891');
    gs1LookupLot($branch, $warehouse, $product, 'LOT-26A');

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['product_lot']));

    $this->getJson('/api/wms/barcode-lookup?code=' . rawurlencode('(01)08991234567893(17)270200(10)LOT-26A'))
        ->assertNotFound()
        ->assertJsonPath('error_code', 'wms.barcode_not_found');
});

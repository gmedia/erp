<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehouseZone;
use App\Services\Wms\WmsZplLabelGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('wms');

/**
 * @return array{0: Company, 1: Branch}
 */
function zplTestCompanyBranch(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function zplTestWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'code' => 'WH-' . strtoupper(fake()->unique()->bothify('??##')),
    ]);
}

function zplTestBin(Warehouse $warehouse, array $overrides = []): WarehouseBin
{
    $zone = WarehouseZone::query()->create([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'code' => 'Z-' . strtoupper(fake()->unique()->bothify('??##')),
        'name' => 'Zona Label',
        'zone_type' => 'storage',
        'temperature_class' => 'ambient',
        'is_active' => true,
    ]);

    return WarehouseBin::query()->create(array_merge([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'warehouse_zone_id' => $zone->id,
        'code' => 'B-01-01',
        'barcode' => 'BIN-01',
        'bin_type' => 'storage',
        'pick_sequence' => 1,
        'is_pickable' => true,
        'is_putaway_allowed' => true,
        'is_active' => true,
    ], $overrides));
}

function zplTestLot(
    Company $company,
    Branch $branch,
    Warehouse $warehouse,
    string $lotNumber,
    array $productOverrides = [],
    array $lotOverrides = [],
): ProductLot {
    $product = Product::factory()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => null,
        'code' => '08991234567891',
        'name' => 'Pasta Gigi',
        'tracking_mode' => Product::TRACKING_LOT,
        'status' => 'active',
    ], $productOverrides));

    return ProductLot::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'lot_number' => $lotNumber,
        'expiry_date' => '2027-02-28',
        'qty_on_hand' => '50.00',
        'qty_reserved' => '0.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ], $lotOverrides));
}

test('bin label generator produces 4x2 and 4x6 ZPL II labels with header from settings', function () {
    DB::table('settings')->updateOrInsert(
        ['key' => 'company_name'],
        ['group' => 'general', 'value' => 'PT Contoh Sejahtera', 'type' => 'string', 'updated_at' => now(), 'created_at' => now()],
    );

    [, $branch] = zplTestCompanyBranch();
    $warehouse = zplTestWarehouse($branch);
    $bin = zplTestBin($warehouse);
    $generator = app(WmsZplLabelGenerator::class);

    $label4x2 = $generator->generateBinLabel($bin);
    $label4x6 = $generator->generateBinLabel($bin, WmsZplLabelGenerator::FORMAT_4X6);

    expect($label4x2)
        ->toStartWith('^XA')
        ->toContain('^PW812')
        ->toContain('^LL406')
        ->toContain('^BCN,100,N,N,N')
        ->toContain('PT Contoh Sejahtera')
        ->toContain('BIN B-01-01')
        ->toContain('HRI BIN-01')
        ->toEndWith('^XZ')
        ->and($label4x6)->toContain('^LL1218');
});

test('lot label generator emits GS1-128 barcode data and HRI for product, expiry, and lot', function () {
    [$company, $branch] = zplTestCompanyBranch();
    $warehouse = zplTestWarehouse($branch);
    $lot = zplTestLot($company, $branch, $warehouse, 'LOT-26A');
    $generator = app(WmsZplLabelGenerator::class);

    $zpl = $generator->generateLotLabel($lot);

    expect($zpl)
        ->toContain('^BCN,100,N,N,N')
        ->toContain('^FD>;01089912345678911727022810LOT-26A^FS')
        ->toContain('(01)08991234567891(17)270228(10)LOT-26A')
        ->toContain('Pasta Gigi')
        ->toContain('^LL1218');
});

test('ZPL generator sanitizes command prefixes and control bytes in every dynamic field', function () {
    [$company, $branch] = zplTestCompanyBranch();
    $warehouse = zplTestWarehouse($branch);
    $lot = zplTestLot(
        $company,
        $branch,
        $warehouse,
        'LOT^JUS~JA^HY',
        ['name' => "Evil~JA^JUS^HY\x01\x1F\x7F"],
    );
    $generator = app(WmsZplLabelGenerator::class);

    $zpl = $generator->generateLotLabel($lot);
    $sanitized = $generator->sanitize("A\x00B\x1FC\x7FD^JUS~JA^HY");

    expect($zpl)
        ->not->toContain('^JUS')
        ->not->toContain('~JA')
        ->not->toContain('^HY')
        ->not->toContain("\x00")
        ->not->toContain("\x01")
        ->not->toContain("\x1F")
        ->not->toContain("\x7F")
        ->toContain('LOTJUSJAHY')
        ->and(preg_match('/[\x00-\x1F\x7F]/', $zpl))->toBe(0)
        ->and($sanitized)->toBe('A B C DJUSJAHY')
        ->and(preg_match('/[\x00-\x1F\x7F]/', $sanitized))->toBe(0);
});

test('label endpoints return ZPL for authorized users and hide foreign company records', function () {
    [$company, $branch] = zplTestCompanyBranch();
    [$foreignCompany, $foreignBranch] = zplTestCompanyBranch();
    $warehouse = zplTestWarehouse($branch);
    $foreignWarehouse = zplTestWarehouse($foreignBranch);
    $bin = zplTestBin($warehouse);
    $lot = zplTestLot($company, $branch, $warehouse, 'LOT-26A');
    $foreignLot = zplTestLot($foreignCompany, $foreignBranch, $foreignWarehouse, 'LOT-FOREIGN', ['code' => 'FOREIGN-PRODUCT']);

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['warehouse_location', 'product_lot']));

    $this->getJson("/api/wms/labels/bin/{$bin->ulid}")
        ->assertOk()
        ->assertJsonPath('data.type', 'bin')
        ->assertJsonPath('data.format', '4x2')
        ->assertJsonPath('data.zpl', fn (string $zpl): bool => str_contains($zpl, '^BCN,100,N,N,N'));

    $this->getJson("/api/wms/labels/lot/{$lot->ulid}?format=4x2")
        ->assertOk()
        ->assertJsonPath('data.type', 'lot')
        ->assertJsonPath('data.format', '4x2')
        ->assertJsonPath('data.zpl', fn (string $zpl): bool => str_contains($zpl, '(01)08991234567891'));

    $this->getJson('/api/wms/labels?type=lot&ulid=' . $lot->ulid)
        ->assertOk()
        ->assertJsonPath('data.type', 'lot');

    $this->getJson("/api/wms/labels/lots/{$lot->ulid}")
        ->assertOk()
        ->assertJsonPath('data.type', 'lot');

    $this->getJson("/api/wms/labels/lot/{$lot->ulid}?format=8x10")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['format']);

    $this->getJson("/api/wms/labels/lot/{$foreignLot->ulid}")->assertNotFound();
});

test('label endpoints require a WMS or inventory permission', function () {
    [$company, $branch] = zplTestCompanyBranch();
    $warehouse = zplTestWarehouse($branch);
    $bin = zplTestBin($warehouse);

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['purchase_request']));

    $this->getJson("/api/wms/labels/bin/{$bin->ulid}")->assertForbidden();
});

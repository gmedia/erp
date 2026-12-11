<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehouseRack;
use App\Models\WarehouseZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('wms');

const WMS_LOCATION_PERMISSIONS = [
    'warehouse_location',
    'warehouse_location.create',
    'warehouse_location.edit',
    'warehouse_location.delete',
];

/**
 * @return array{0: Company, 1: Branch}
 */
function wmsLocationCompanyBranch(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function wmsLocationUser(Branch $branch, array $extraPermissions = []): User
{
    return CreatesBranchScopedUser::make($branch->id, WMS_LOCATION_PERMISSIONS, $extraPermissions);
}

function wmsLocationWarehouse(Branch $branch, array $overrides = []): Warehouse
{
    return Warehouse::factory()->create(array_merge(['branch_id' => $branch->id], $overrides));
}

function wmsLocationZone(Warehouse $warehouse, array $overrides = []): WarehouseZone
{
    return WarehouseZone::query()->create(array_merge([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'code' => 'Z-' . Str::upper(Str::random(8)),
        'name' => 'Zona ' . Str::random(6),
        'zone_type' => 'storage',
        'temperature_class' => 'ambient',
        'is_active' => true,
    ], $overrides));
}

function wmsLocationRack(WarehouseZone $zone, array $overrides = []): WarehouseRack
{
    return WarehouseRack::query()->create(array_merge([
        'company_id' => $zone->company_id,
        'warehouse_id' => $zone->warehouse_id,
        'warehouse_zone_id' => $zone->id,
        'code' => 'R-' . Str::upper(Str::random(8)),
        'name' => 'Rak ' . Str::random(6),
        'is_active' => true,
    ], $overrides));
}

function wmsLocationBin(WarehouseZone $zone, ?WarehouseRack $rack = null, array $overrides = []): WarehouseBin
{
    return WarehouseBin::query()->create(array_merge([
        'company_id' => $zone->company_id,
        'warehouse_id' => $zone->warehouse_id,
        'warehouse_zone_id' => $zone->id,
        'warehouse_rack_id' => $rack?->id,
        'code' => 'B-' . Str::upper(Str::random(8)),
        'bin_type' => 'storage',
        'pick_sequence' => 100,
        'is_pickable' => true,
        'is_putaway_allowed' => true,
        'is_active' => true,
    ], $overrides));
}

function wmsLocationMovement(Warehouse $warehouse, ?WarehouseBin $bin = null, array $overrides = []): StockMovement
{
    return StockMovement::factory()->create(array_merge([
        'product_id' => Product::factory()->create(['status' => 'active'])->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_bin_id' => $bin?->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '5.0000',
        'quantity_out' => '0.0000',
        'balance_after' => '5.0000',
    ], $overrides));
}

it('menyediakan skema hierarki aditif dan kolom bin nullable pada pergerakan stok', function () {
    foreach (['warehouse_zones', 'warehouse_racks', 'warehouse_bins'] as $table) {
        $ulid = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

        expect($ulid)->not->toBeNull()
            ->and($ulid['nullable'])->toBeFalse()
            ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();
    }

    $stockBin = collect(Schema::getColumns('stock_movements'))->firstWhere('name', 'warehouse_bin_id');

    expect($stockBin)->not->toBeNull()
        ->and($stockBin['nullable'])->toBeTrue()
        ->and(Schema::hasIndex('stock_movements', ['warehouse_id', 'warehouse_bin_id', 'product_id']))->toBeTrue();

    expect((new WarehouseZone)->getRouteKeyName())->toBe('ulid')
        ->and((new WarehouseRack)->getRouteKeyName())->toBe('ulid')
        ->and((new WarehouseBin)->getRouteKeyName())->toBe('ulid');
});

it('CRUD zona memakai ULID dan JSON memuat id serta ulid', function () {
    [$company, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);
    Sanctum::actingAs(wmsLocationUser($branch));

    $response = $this->postJson('/api/warehouse-zones', [
        'warehouse_id' => $warehouse->id,
        'code' => 'Z-RCV-01',
        'name' => 'Receiving Utama',
        'zone_type' => 'receiving',
        'temperature_class' => 'ambient',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.company_id', $company->id)
        ->assertJsonPath('data.warehouse_id', $warehouse->id)
        ->assertJsonPath('data.code', 'Z-RCV-01')
        ->assertJsonPath('data.zone_type', 'receiving')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonStructure(['data' => ['id', 'ulid', 'warehouse' => ['id', 'ulid']]]);

    $ulid = $response->json('data.ulid');
    $zone = WarehouseZone::query()->where('ulid', $ulid)->firstOrFail();

    expect($ulid)->toHaveLength(26)->and($ulid)->toBe(strtolower($ulid));

    $this->getJson("/api/warehouse-zones/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $zone->id)
        ->assertJsonPath('data.ulid', $zone->ulid);

    $this->putJson("/api/warehouse-zones/{$ulid}", ['name' => 'Receiving Baru'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Receiving Baru');

    $this->deleteJson("/api/warehouse-zones/{$ulid}")->assertNoContent();

    expect(WarehouseZone::query()->whereKey($zone->id)->exists())->toBeFalse();
});

it('CRUD rak dan bin memakai ULID serta memuat relasi zona dan rak', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);
    $zone = wmsLocationZone($warehouse);
    Sanctum::actingAs(wmsLocationUser($branch));

    $rackResponse = $this->postJson('/api/warehouse-racks', [
        'warehouse_id' => $warehouse->id,
        'warehouse_zone_id' => $zone->id,
        'code' => 'R-01',
        'name' => 'Rak Satu',
        'aisle' => 'A1',
        'max_weight_kg' => '120.5',
    ]);

    $rackResponse->assertCreated()
        ->assertJsonPath('data.warehouse_zone_id', $zone->id)
        ->assertJsonPath('data.aisle', 'A1')
        ->assertJsonPath('data.max_weight_kg', '120.50')
        ->assertJsonPath('data.zone.ulid', $zone->ulid);

    $rack = WarehouseRack::query()->where('ulid', $rackResponse->json('data.ulid'))->firstOrFail();

    $binResponse = $this->postJson('/api/warehouse-bins', [
        'warehouse_id' => $warehouse->id,
        'warehouse_zone_id' => $zone->id,
        'warehouse_rack_id' => $rack->id,
        'code' => 'Z1-R01-L02-B04',
        'barcode' => 'BC-Z1-R01-L02-B04',
        'level' => 'L02',
        'position' => 'B04',
        'bin_type' => 'pick_face',
        'max_weight_kg' => '80',
        'max_volume_m3' => '1.25',
        'max_units' => '100',
        'pick_sequence' => 5,
    ]);

    $binResponse->assertCreated()
        ->assertJsonPath('data.code', 'Z1-R01-L02-B04')
        ->assertJsonPath('data.barcode', 'BC-Z1-R01-L02-B04')
        ->assertJsonPath('data.bin_type', 'pick_face')
        ->assertJsonPath('data.max_weight_kg', '80.00')
        ->assertJsonPath('data.max_volume_m3', '1.2500')
        ->assertJsonPath('data.max_units', '100.0000')
        ->assertJsonPath('data.pick_sequence', 5)
        ->assertJsonPath('data.rack.ulid', $rack->ulid)
        ->assertJsonPath('data.zone.ulid', $zone->ulid);

    $binUlid = $binResponse->json('data.ulid');

    $this->getJson("/api/warehouse-racks/{$rack->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $rack->ulid);

    $this->getJson("/api/warehouse-bins/{$binUlid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $binUlid)
        ->assertJsonPath('data.warehouse_rack_id', $rack->id);

    $this->putJson("/api/warehouse-bins/{$binUlid}", ['level' => 'L03'])
        ->assertOk()
        ->assertJsonPath('data.level', 'L03');

    $this->deleteJson("/api/warehouse-bins/{$binUlid}")->assertNoContent();
    $this->deleteJson("/api/warehouse-racks/{$rack->ulid}")->assertNoContent();

    expect(WarehouseBin::query()->where('ulid', $binUlid)->exists())->toBeFalse()
        ->and(WarehouseRack::query()->whereKey($rack->id)->exists())->toBeFalse();
});

it('menegakkan kode unik per gudang dengan self-ignore saat update', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouseA = wmsLocationWarehouse($branch);
    $warehouseB = wmsLocationWarehouse($branch);
    $zoneA = wmsLocationZone($warehouseA, ['code' => 'Z-01']);
    $zoneB = wmsLocationZone($warehouseA, ['code' => 'Z-02']);
    Sanctum::actingAs(wmsLocationUser($branch));

    $this->postJson('/api/warehouse-zones', [
        'warehouse_id' => $warehouseA->id,
        'code' => 'Z-01',
        'name' => 'Duplikat',
        'zone_type' => 'storage',
    ])->assertUnprocessable()->assertJsonValidationErrors('code');

    $this->postJson('/api/warehouse-zones', [
        'warehouse_id' => $warehouseB->id,
        'code' => 'Z-01',
        'name' => 'Gudang Lain',
        'zone_type' => 'storage',
    ])->assertCreated();

    $this->putJson("/api/warehouse-zones/{$zoneA->ulid}", ['code' => 'Z-01'])
        ->assertOk()
        ->assertJsonPath('data.code', 'Z-01');

    $this->putJson("/api/warehouse-zones/{$zoneA->ulid}", ['code' => 'Z-02'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('code');

    $this->putJson("/api/warehouse-zones/{$zoneB->ulid}", ['warehouse_id' => $warehouseB->id])
        ->assertOk()
        ->assertJsonPath('data.warehouse_id', $warehouseB->id);
});

it('menegakkan barcode unik per perusahaan dan mengizinkan banyak barcode null', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);
    $zone = wmsLocationZone($warehouse);
    wmsLocationBin($zone, null, ['barcode' => 'BC-01']);
    wmsLocationBin($zone, null, ['barcode' => null]);
    wmsLocationBin($zone, null, ['barcode' => null]);
    Sanctum::actingAs(wmsLocationUser($branch));

    $this->postJson('/api/warehouse-bins', [
        'warehouse_id' => $warehouse->id,
        'warehouse_zone_id' => $zone->id,
        'code' => 'B-DUP',
        'barcode' => 'BC-01',
    ])->assertUnprocessable()->assertJsonValidationErrors('barcode');

    $this->postJson('/api/warehouse-bins', [
        'warehouse_id' => $warehouse->id,
        'warehouse_zone_id' => $zone->id,
        'code' => 'B-NULL',
        'barcode' => null,
    ])->assertCreated();

    [$otherCompany, $otherBranch] = wmsLocationCompanyBranch();
    $otherWarehouse = wmsLocationWarehouse($otherBranch);
    $otherZone = wmsLocationZone($otherWarehouse);
    wmsLocationBin($otherZone, null, ['barcode' => 'BC-01']);

    expect($otherCompany->id)->not->toBe($zone->company_id);
});

it('menolak hierarki lintas gudang dan lintas perusahaan dengan 422', function () {
    [$company, $branch] = wmsLocationCompanyBranch();
    $warehouseA = wmsLocationWarehouse($branch);
    $warehouseB = wmsLocationWarehouse($branch);
    $zoneA = wmsLocationZone($warehouseA);
    $zoneB = wmsLocationZone($warehouseB);
    $rackB = wmsLocationRack($zoneB);
    Sanctum::actingAs(wmsLocationUser($branch));

    $this->postJson('/api/warehouse-racks', [
        'warehouse_id' => $warehouseA->id,
        'warehouse_zone_id' => $zoneB->id,
        'code' => 'R-CROSS',
        'name' => 'Rak Lintas',
    ])->assertUnprocessable()->assertJsonValidationErrors('warehouse_zone_id');

    $this->postJson('/api/warehouse-bins', [
        'warehouse_id' => $warehouseA->id,
        'warehouse_zone_id' => $zoneA->id,
        'warehouse_rack_id' => $rackB->id,
        'code' => 'B-CROSS-RACK',
    ])->assertUnprocessable()->assertJsonValidationErrors('warehouse_rack_id');

    $bin = wmsLocationBin($zoneA, wmsLocationRack($zoneA));
    $otherZoneSameWarehouse = wmsLocationZone($warehouseA);

    $this->putJson("/api/warehouse-bins/{$bin->ulid}", ['warehouse_zone_id' => $otherZoneSameWarehouse->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('warehouse_rack_id');

    [, $otherBranch] = wmsLocationCompanyBranch();
    $otherWarehouse = wmsLocationWarehouse($otherBranch);
    $otherZone = wmsLocationZone($otherWarehouse);

    $this->postJson('/api/warehouse-zones', [
        'warehouse_id' => $otherWarehouse->id,
        'code' => 'Z-XC',
        'name' => 'Zona Perusahaan Lain',
        'zone_type' => 'storage',
    ])->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');

    $this->postJson('/api/warehouse-racks', [
        'warehouse_id' => $warehouseA->id,
        'warehouse_zone_id' => $otherZone->id,
        'code' => 'R-XC',
        'name' => 'Rak Zona Perusahaan Lain',
    ])->assertUnprocessable()->assertJsonValidationErrors('warehouse_zone_id');

    expect($company->id)->not->toBe($otherZone->company_id);
});

it('menolak hapus zona, rak, atau bin yang masih dipakai dengan 422', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);
    $zoneWithRack = wmsLocationZone($warehouse);
    $rack = wmsLocationRack($zoneWithRack);
    $zoneWithBin = wmsLocationZone($warehouse);
    wmsLocationBin($zoneWithBin);
    $zoneForRackBin = wmsLocationZone($warehouse);
    $rackWithBin = wmsLocationRack($zoneForRackBin);
    $bin = wmsLocationBin($zoneForRackBin, $rackWithBin);
    $zoneOfBin = $bin->zone;
    wmsLocationMovement($warehouse, $bin);
    Sanctum::actingAs(wmsLocationUser($branch));

    $this->deleteJson("/api/warehouse-zones/{$zoneWithRack->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.location_in_use');

    $this->deleteJson("/api/warehouse-zones/{$zoneWithBin->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.location_in_use');

    $this->deleteJson("/api/warehouse-racks/{$rack->ulid}")->assertNoContent();

    $this->deleteJson("/api/warehouse-racks/{$rackWithBin->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.location_in_use');

    $this->deleteJson("/api/warehouse-bins/{$bin->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.location_in_use');

    $emptyZone = wmsLocationZone($warehouse);

    $this->deleteJson("/api/warehouse-zones/{$emptyZone->ulid}")->assertNoContent();

    expect($zoneOfBin->fresh())->not->toBeNull();
});

it('menolak re-parent lokasi non-kosong dan hapus gudang yang masih dipakai', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouseA = wmsLocationWarehouse($branch);
    $warehouseB = wmsLocationWarehouse($branch);
    $zone = wmsLocationZone($warehouseA);
    $zoneB = wmsLocationZone($warehouseB);
    $rack = wmsLocationRack($zone);
    wmsLocationBin($zone, $rack);

    Sanctum::actingAs(wmsLocationUser($branch, ['warehouse', 'warehouse.delete']));

    $this->putJson("/api/warehouse-zones/{$zone->ulid}", ['warehouse_id' => $warehouseB->id])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.location_in_use');

    $this->putJson("/api/warehouse-racks/{$rack->ulid}", [
        'warehouse_id' => $warehouseB->id,
        'warehouse_zone_id' => $zoneB->id,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.location_in_use');

    $this->deleteJson("/api/warehouses/{$warehouseA->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.warehouse_in_use');
});

it('menolak desimal yang melebihi digit integer kolom', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);
    $zone = wmsLocationZone($warehouse);

    Sanctum::actingAs(wmsLocationUser($branch));

    $this->postJson('/api/warehouse-racks', [
        'warehouse_id' => $warehouse->id,
        'warehouse_zone_id' => $zone->id,
        'code' => 'R-BIG',
        'name' => 'Rak Besar',
        'max_weight_kg' => '1000000000000.00',
    ])->assertUnprocessable()->assertJsonValidationErrors('max_weight_kg');
});

it('menolak ULID milik perusahaan lain dengan 404 dan menyembunyikannya dari daftar', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);
    $zone = wmsLocationZone($warehouse);
    $rack = wmsLocationRack($zone);
    $bin = wmsLocationBin($zone, $rack);

    [, $otherBranch] = wmsLocationCompanyBranch();
    $otherWarehouse = wmsLocationWarehouse($otherBranch);
    $otherZone = wmsLocationZone($otherWarehouse);
    $otherRack = wmsLocationRack($otherZone);
    $otherBin = wmsLocationBin($otherZone, $otherRack);

    Sanctum::actingAs(wmsLocationUser($branch));

    $this->getJson("/api/warehouse-zones/{$otherZone->ulid}")->assertNotFound();
    $this->putJson("/api/warehouse-zones/{$otherZone->ulid}", ['name' => 'Bocor'])->assertNotFound();
    $this->deleteJson("/api/warehouse-zones/{$otherZone->ulid}")->assertNotFound();

    $this->getJson("/api/warehouse-racks/{$otherRack->ulid}")->assertNotFound();
    $this->getJson("/api/warehouse-bins/{$otherBin->ulid}")->assertNotFound();

    $this->getJson('/api/warehouse-zones?per_page=100')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $zone->ulid);

    $this->getJson('/api/warehouse-racks?per_page=100')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $rack->ulid);

    $this->getJson('/api/warehouse-bins?per_page=100')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $bin->ulid);
});

it('menolak id numerik saat fallback ULID nonaktif', function () {
    config(['ulid.numeric_route_fallback' => false]);

    [, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);
    $zone = wmsLocationZone($warehouse);
    $rack = wmsLocationRack($zone);
    $bin = wmsLocationBin($zone, $rack);
    Sanctum::actingAs(wmsLocationUser($branch));

    $this->getJson("/api/warehouse-zones/{$zone->id}")->assertNotFound();
    $this->getJson("/api/warehouse-racks/{$rack->id}")->assertNotFound();
    $this->getJson("/api/warehouse-bins/{$bin->id}")->assertNotFound();

    $this->getJson("/api/warehouse-zones/{$zone->ulid}")->assertOk();
    $this->getJson("/api/warehouse-racks/{$rack->ulid}")->assertOk();
    $this->getJson("/api/warehouse-bins/{$bin->ulid}")->assertOk();
});

it('memfilter daftar zona, rak, dan bin sesuai parameter', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouseA = wmsLocationWarehouse($branch);
    $warehouseB = wmsLocationWarehouse($branch);
    $zoneStorage = wmsLocationZone($warehouseA, ['code' => 'Z-STOR', 'name' => 'Penyimpanan', 'zone_type' => 'storage']);
    $zonePicking = wmsLocationZone($warehouseA, ['code' => 'Z-PICK', 'name' => 'Pengambilan', 'zone_type' => 'picking', 'is_active' => false]);
    wmsLocationZone($warehouseB, ['code' => 'Z-OTHER', 'zone_type' => 'storage']);

    $rack = wmsLocationRack($zoneStorage, ['code' => 'R-01']);
    $binPick = wmsLocationBin($zoneStorage, $rack, ['code' => 'B-PICK', 'barcode' => 'BC-PICK', 'bin_type' => 'pick_face']);
    wmsLocationBin($zoneStorage, null, ['code' => 'B-STAGE', 'bin_type' => 'staging']);

    Sanctum::actingAs(wmsLocationUser($branch));

    $this->getJson('/api/warehouse-zones?' . http_build_query(['warehouse_id' => $warehouseA->id, 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->getJson('/api/warehouse-zones?' . http_build_query(['zone_type' => 'picking', 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $zonePicking->ulid);

    $this->getJson('/api/warehouse-zones?' . http_build_query(['is_active' => 0, 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $zonePicking->ulid);

    $this->getJson('/api/warehouse-zones?' . http_build_query(['search' => 'Penyimpanan', 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $zoneStorage->ulid);

    $this->getJson('/api/warehouse-racks?' . http_build_query(['warehouse_zone_id' => $zoneStorage->id, 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $rack->ulid);

    $this->getJson('/api/warehouse-bins?' . http_build_query(['warehouse_rack_id' => $rack->id, 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $binPick->ulid);

    $this->getJson('/api/warehouse-bins?' . http_build_query(['barcode' => 'BC-PICK', 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $binPick->ulid);

    $this->getJson('/api/warehouse-bins?' . http_build_query(['bin_type' => 'staging', 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', 'B-STAGE');

    $this->getJson('/api/warehouse-bins?' . http_build_query(['search' => 'BC-PICK', 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $binPick->ulid);
});

it('menjaga pergerakan stok level gudang tetap kompatibel dengan bin opsional', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);
    $zone = wmsLocationZone($warehouse);
    $bin = wmsLocationBin($zone);

    $warehouseLevel = wmsLocationMovement($warehouse);
    $binLevel = wmsLocationMovement($warehouse, $bin);

    expect($warehouseLevel->warehouse_bin_id)->toBeNull()
        ->and($warehouseLevel->warehouseBin)->toBeNull()
        ->and($binLevel->warehouse_bin_id)->toBe($bin->id)
        ->and($binLevel->warehouseBin?->ulid)->toBe($bin->ulid)
        ->and(StockMovement::query()->whereKey($warehouseLevel->id)->value('warehouse_bin_id'))->toBeNull();
});

it('membaca company_id gudang saat mengakses lokasi perusahaan non-default tanpa cabang', function () {
    $company = Company::factory()->create(['is_default' => false]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
    $zone = wmsLocationZone($warehouse);
    Sanctum::actingAs(wmsLocationUser($branch, ['view_all_branches']));

    $this->putJson("/api/warehouse-zones/{$zone->ulid}", ['name' => 'Nama Baru'])
        ->assertOk()
        ->assertJsonPath('data.company_id', $company->id)
        ->assertJsonPath('data.name', 'Nama Baru');
});

it('menolak warehouse_id berawalan plus yang menunjuk gudang lain tanpa 500', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouseA = wmsLocationWarehouse($branch);
    $warehouseB = wmsLocationWarehouse($branch);
    $zoneA = wmsLocationZone($warehouseA, ['code' => 'Z-PLUS-A']);
    wmsLocationZone($warehouseB, ['code' => 'Z-PLUS-B']);
    Sanctum::actingAs(wmsLocationUser($branch));

    $this->putJson("/api/warehouse-zones/{$zoneA->ulid}", [
        'warehouse_id' => '+' . $warehouseB->id,
        'code' => 'Z-PLUS-B',
    ])->assertUnprocessable()->assertJsonValidationErrors('code');
});

it('mengembalikan daftar kosong seragam untuk filter gudang asing maupun tidak ada', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);
    wmsLocationZone($warehouse);
    [, $otherBranch] = wmsLocationCompanyBranch();
    $otherWarehouse = wmsLocationWarehouse($otherBranch);
    Sanctum::actingAs(wmsLocationUser($branch));

    $this->getJson('/api/warehouse-zones?' . http_build_query(['warehouse_id' => $otherWarehouse->id]))
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->getJson('/api/warehouse-zones?' . http_build_query(['warehouse_id' => 999999]))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('menolak re-parent tanpa code bila kode lama bentrok di gudang tujuan (bukan HTTP 500)', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouseA = wmsLocationWarehouse($branch);
    $warehouseB = wmsLocationWarehouse($branch);
    $zoneA = wmsLocationZone($warehouseA, ['code' => 'Z-REPARENT']);
    wmsLocationZone($warehouseB, ['code' => 'Z-REPARENT']);
    Sanctum::actingAs(wmsLocationUser($branch));

    $this->putJson("/api/warehouse-zones/{$zoneA->ulid}", ['warehouse_id' => $warehouseB->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('code');
});

it('mewajibkan permission warehouse_location untuk baca dan aksi tulis', function () {
    [, $branch] = wmsLocationCompanyBranch();
    $warehouse = wmsLocationWarehouse($branch);

    Sanctum::actingAs(createTestUserWithPermissions([]));

    $this->getJson('/api/warehouse-zones')->assertForbidden();
    $this->postJson('/api/warehouse-zones', [
        'warehouse_id' => $warehouse->id,
        'code' => 'Z-NO-PERM',
        'name' => 'Tanpa Izin',
    ])->assertForbidden();

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['warehouse_location']));

    $this->getJson('/api/warehouse-zones')->assertOk();
    $this->postJson('/api/warehouse-zones', [
        'warehouse_id' => $warehouse->id,
        'code' => 'Z-READ-ONLY',
        'name' => 'Hanya Baca',
    ])->assertForbidden();
});

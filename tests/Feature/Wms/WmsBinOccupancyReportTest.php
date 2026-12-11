<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehouseZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('wms');

/**
 * @return array{0: Company, 1: Branch, 2: User, 3: Warehouse}
 */
function binOccFixture(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $user = CreatesBranchScopedUser::make($branch->id, ['wms_bin_occupancy_report']);
    $warehouse = Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'code' => 'WH-OCC',
    ]);

    return [$company, $branch, $user, $warehouse];
}

function binOccZone(Warehouse $warehouse, string $code, string $type): WarehouseZone
{
    return WarehouseZone::query()->create([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'code' => $code,
        'name' => 'Zona ' . $code,
        'zone_type' => $type,
        'temperature_class' => 'ambient',
        'is_active' => true,
    ]);
}

function binOccBin(
    WarehouseZone $zone,
    string $code,
    string $type,
    ?string $maxUnits,
    ?string $maxWeight = null,
    ?string $maxVolume = null,
): WarehouseBin {
    return WarehouseBin::query()->create([
        'company_id' => $zone->company_id,
        'warehouse_id' => $zone->warehouse_id,
        'warehouse_zone_id' => $zone->id,
        'code' => $code,
        'bin_type' => $type,
        'pick_sequence' => 100,
        'max_units' => $maxUnits,
        'max_weight_kg' => $maxWeight,
        'max_volume_m3' => $maxVolume,
        'is_pickable' => $type !== 'quarantine',
        'is_putaway_allowed' => true,
        'is_active' => true,
    ]);
}

function binOccProduct(?string $weight, ?string $volume): Product
{
    return Product::factory()->create([
        'status' => 'active',
        'tracking_mode' => Product::TRACKING_NONE,
        'weight_kg' => $weight,
        'volume_m3' => $volume,
    ]);
}

function binOccStock(Warehouse $warehouse, WarehouseBin $bin, Product $product, string $quantity): void
{
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_bin_id' => $bin->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $quantity,
        'quantity_out' => '0.00',
        'balance_after' => $quantity,
        'unit_cost' => '1000.00',
        'average_cost_after' => '1000.00',
    ]);
}

it('menghitung unit, berat, volume, dan utilisasi per bin dengan BCMath', function () {
    [$company, $branch, $user, $warehouse] = binOccFixture();
    $zone = binOccZone($warehouse, 'STO', 'storage');
    $bin = binOccBin($zone, 'A-01-01', 'storage', '100.0000', '50.00', '1.0000');
    $emptyBin = binOccBin($zone, 'A-01-02', 'storage', '100.0000', '50.00', '1.0000');
    $product = binOccProduct('2.0000', '0.010000');

    binOccStock($warehouse, $bin, $product, '10.00');

    Sanctum::actingAs($user, ['*']);

    $response = getJson('/api/reports/wms-bin-occupancy?warehouse_id=' . $warehouse->id)->assertOk();

    $row = collect($response->json('data'))->firstWhere('bin_code', 'A-01-01');

    expect($row['on_hand_units'])->toBe('10.0000')
        ->and($row['weight_used_kg'])->toBe('20.0000')
        ->and($row['volume_used_m3'])->toBe('0.100000')
        ->and($row['unit_utilization_percent'])->toBe('10.00')
        ->and($row['weight_utilization_percent'])->toBe('40.00')
        ->and($row['volume_utilization_percent'])->toBe('10.00')
        ->and($row['is_empty'])->toBeFalse()
        ->and($row['is_over_capacity'])->toBeFalse();

    $empty = collect($response->json('data'))->firstWhere('bin_code', $emptyBin->code);

    expect($empty['on_hand_units'])->toBe('0.0000')
        ->and($empty['is_empty'])->toBeTrue()
        ->and($empty['weight_used_kg'])->toBeNull()
        ->and($empty['unit_utilization_percent'])->toBe('0.00');

    expect($response->json('summary.bins'))->toBe(2)
        ->and($response->json('summary.empty_active_bins'))->toBe(1)
        ->and($response->json('summary.on_hand_units'))->toBe('10.0000')
        ->and($response->json('summary.weight_used_kg'))->toBe('20.0000');
});

it('mengembalikan null berat/volume untuk bin berisi produk tanpa dimensi', function () {
    [$company, $branch, $user, $warehouse] = binOccFixture();
    $zone = binOccZone($warehouse, 'STO', 'storage');
    $bin = binOccBin($zone, 'A-02-01', 'storage', '100.0000', '50.00', '1.0000');
    $product = binOccProduct(null, null);

    binOccStock($warehouse, $bin, $product, '12.00');
    Sanctum::actingAs($user, ['*']);

    $response = getJson('/api/reports/wms-bin-occupancy?warehouse_id=' . $warehouse->id)->assertOk();
    $row = collect($response->json('data'))->firstWhere('bin_code', 'A-02-01');

    expect($row['on_hand_units'])->toBe('12.0000')
        ->and($row['is_empty'])->toBeFalse()
        ->and($row['weight_used_kg'])->toBeNull()
        ->and($row['volume_used_m3'])->toBeNull()
        ->and($row['weight_utilization_percent'])->toBeNull()
        ->and($row['volume_utilization_percent'])->toBeNull()
        ->and($row['is_over_capacity'])->toBeFalse();
});

it('menandai bin karantina dan kelebihan kapasitas serta mendukung filter', function () {
    [$company, $branch, $user, $warehouse] = binOccFixture();
    $zone = binOccZone($warehouse, 'STO', 'storage');
    $quarantineZone = binOccZone($warehouse, 'QRN', 'quarantine');
    $overBin = binOccBin($zone, 'A-01-01', 'storage', '100.0000', '50.00', '1.0000');
    $quarantineBin = binOccBin($quarantineZone, 'QRN-01', 'quarantine', '10.0000');
    $emptyBin = binOccBin($zone, 'A-01-02', 'storage', '100.0000');
    $product = binOccProduct('2.0000', '0.010000');

    binOccStock($warehouse, $overBin, $product, '120.00');

    Sanctum::actingAs($user, ['*']);

    $all = getJson('/api/reports/wms-bin-occupancy?warehouse_id=' . $warehouse->id)->assertOk();

    $over = collect($all->json('data'))->firstWhere('bin_code', $overBin->code);
    $quarantine = collect($all->json('data'))->firstWhere('bin_code', $quarantineBin->code);

    expect($over['is_over_capacity'])->toBeTrue()
        ->and($over['unit_utilization_percent'])->toBe('120.00')
        ->and($over['weight_utilization_percent'])->toBe('480.00')
        ->and($quarantine['is_quarantine'])->toBeTrue()
        ->and($all->json('summary.over_capacity_bins'))->toBe(1)
        ->and($all->json('summary.quarantine_bins'))->toBe(1);

    $emptyOnly = getJson(
        '/api/reports/wms-bin-occupancy?warehouse_id=' . $warehouse->id . '&only_empty=1',
    )->assertOk();

    expect(collect($emptyOnly->json('data'))->pluck('bin_code')->all())
        ->toEqualCanonicalizing([$quarantineBin->code, $emptyBin->code]);

    $overOnly = getJson(
        '/api/reports/wms-bin-occupancy?warehouse_id=' . $warehouse->id . '&only_over_capacity=1',
    )->assertOk();

    expect(collect($overOnly->json('data'))->pluck('bin_code')->all())->toBe([$overBin->code]);
});

it('membatasi laporan pada perusahaan dan cabang user', function () {
    [$company, $branch, $user, $warehouse] = binOccFixture();
    $zone = binOccZone($warehouse, 'STO', 'storage');
    binOccBin($zone, 'A-01-01', 'storage', '100.0000');

    $otherCompany = Company::factory()->create();
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $otherWarehouse = Warehouse::factory()->create([
        'branch_id' => $otherBranch->id,
        'code' => 'WH-OTHER',
    ]);
    $otherZone = binOccZone($otherWarehouse, 'STO', 'storage');
    binOccBin($otherZone, 'X-01-01', 'storage', '100.0000');

    Sanctum::actingAs($user, ['*']);

    $response = getJson('/api/reports/wms-bin-occupancy')->assertOk();

    expect(collect($response->json('data'))->pluck('bin_code')->all())->toBe(['A-01-01']);

    $branchUser = CreatesBranchScopedUser::make($otherBranch->id, ['wms_bin_occupancy_report']);
    Sanctum::actingAs($branchUser, ['*']);

    $otherResponse = getJson('/api/reports/wms-bin-occupancy')->assertOk();

    expect(collect($otherResponse->json('data'))->pluck('bin_code')->all())->toBe(['X-01-01']);
});

it('menolak akses tanpa permission laporan', function () {
    [$company, $branch, , $warehouse] = binOccFixture();
    $zone = binOccZone($warehouse, 'STO', 'storage');
    binOccBin($zone, 'A-01-01', 'storage', '100.0000');

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['warehouse_location']), ['*']);

    getJson('/api/reports/wms-bin-occupancy')->assertForbidden();
});

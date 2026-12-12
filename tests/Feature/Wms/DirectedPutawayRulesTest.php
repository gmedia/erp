<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePutawayRule;
use App\Models\WarehouseZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('wms');

const PUTAWAY_PERMISSIONS = [
    'warehouse_putaway_rule',
    'warehouse_putaway_rule.create',
    'warehouse_putaway_rule.edit',
    'warehouse_putaway_rule.delete',
];

/**
 * @return array{0: Company, 1: Branch}
 */
function putawayCompanyBranch(): array
{
    // Migrasi menyisipkan satu perusahaan default (id 1); jadikan perusahaan uji ini satu-satunya
    // default agar `putawayProduct()` (yang memakai default) berada di perusahaan aktif user uji.
    Company::query()->where('is_default', true)->update(['is_default' => false]);
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function putawayUser(Branch $branch, array $extraPermissions = []): User
{
    return CreatesBranchScopedUser::make($branch->id, PUTAWAY_PERMISSIONS, $extraPermissions);
}

function putawayWarehouse(Branch $branch, array $overrides = []): Warehouse
{
    return Warehouse::factory()->create(array_merge(['branch_id' => $branch->id], $overrides));
}

function putawayZone(Warehouse $warehouse, array $overrides = []): WarehouseZone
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

function putawayBin(WarehouseZone $zone, array $overrides = []): WarehouseBin
{
    return WarehouseBin::query()->create(array_merge([
        'company_id' => $zone->company_id,
        'warehouse_id' => $zone->warehouse_id,
        'warehouse_zone_id' => $zone->id,
        'code' => 'B-' . Str::upper(Str::random(8)),
        'bin_type' => 'storage',
        'pick_sequence' => 100,
        'is_pickable' => true,
        'is_putaway_allowed' => true,
        'is_active' => true,
    ], $overrides));
}

function putawayRule(Warehouse $warehouse, array $overrides = []): WarehousePutawayRule
{
    return WarehousePutawayRule::query()->create(array_merge([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'name' => 'Aturan ' . Str::random(6),
        'priority' => 100,
        'target_bin_type' => 'storage',
        'prefer_same_product_bin' => false,
        'prefer_same_lot_bin' => false,
        'is_active' => true,
    ], $overrides));
}

function putawayProduct(array $overrides = []): Product
{
    return Product::factory()->create(array_merge([
        'status' => 'active',
        // Produk harus berada di perusahaan aktif agar lolos scope `visibleToCompany()`.
        'company_id' => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id'),
        'branch_id' => null,
    ], $overrides));
}

function putawayMovement(
    Warehouse $warehouse,
    WarehouseBin $bin,
    Product $product,
    string $quantityIn = '0.0000',
    string $quantityOut = '0.0000',
): StockMovement {
    return StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_bin_id' => $bin->id,
        'movement_type' => bccomp($quantityIn, '0', 4) > 0 ? 'goods_receipt' : 'sales',
        'quantity_in' => $quantityIn,
        'quantity_out' => $quantityOut,
        'balance_after' => bcsub($quantityIn, $quantityOut, 4),
    ]);
}

it('menyediakan skema aturan putaway aditif dengan ULID dan FK RESTRICT', function () {
    $ulid = collect(Schema::getColumns('warehouse_putaway_rules'))->firstWhere('name', 'ulid');

    expect($ulid)->not->toBeNull()
        ->and($ulid['nullable'])->toBeFalse()
        ->and(Schema::hasIndex('warehouse_putaway_rules', ['ulid'], 'unique'))->toBeTrue()
        ->and((new WarehousePutawayRule)->getRouteKeyName())->toBe('ulid');

    foreach (['company_id', 'warehouse_id', 'product_category_id', 'product_id', 'target_zone_id'] as $column) {
        expect(collect(Schema::getColumns('warehouse_putaway_rules'))->firstWhere('name', $column))->not->toBeNull();
    }

    $foreignKeys = collect(Schema::getForeignKeys('warehouse_putaway_rules'));
    $restricted = $foreignKeys
        ->filter(fn (array $fk): bool => in_array($fk['on_delete'], ['restrict', 'RESTRICT'], true))
        ->pluck('columns')
        ->flatten()
        ->all();

    expect($restricted)->toContain('company_id', 'warehouse_id', 'product_category_id', 'product_id', 'target_zone_id');
});

it('CRUD aturan putaway memakai ULID dan memuat relasi', function () {
    [$company, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $zone = putawayZone($warehouse);
    $category = ProductCategory::factory()->create();
    $product = putawayProduct(['product_category_id' => $category->id]);
    Sanctum::actingAs(putawayUser($branch));

    $response = $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouse->id,
        'name' => 'Zona Dingin Produk Segar',
        'priority' => 10,
        'product_category_id' => $category->id,
        'product_id' => $product->id,
        'required_temperature_class' => 'chilled',
        'target_zone_id' => $zone->id,
        'target_bin_type' => 'storage',
        'prefer_same_product_bin' => true,
        'prefer_same_lot_bin' => true,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.company_id', $company->id)
        ->assertJsonPath('data.warehouse_id', $warehouse->id)
        ->assertJsonPath('data.name', 'Zona Dingin Produk Segar')
        ->assertJsonPath('data.priority', 10)
        ->assertJsonPath('data.product_category_id', $category->id)
        ->assertJsonPath('data.product_id', $product->id)
        ->assertJsonPath('data.required_temperature_class', 'chilled')
        ->assertJsonPath('data.target_zone_id', $zone->id)
        ->assertJsonPath('data.prefer_same_product_bin', true)
        ->assertJsonPath('data.prefer_same_lot_bin', true)
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.warehouse.ulid', $warehouse->ulid)
        ->assertJsonPath('data.target_zone.ulid', $zone->ulid)
        ->assertJsonPath('data.product.ulid', $product->ulid)
        ->assertJsonStructure(['data' => ['id', 'ulid', 'warehouse' => ['id', 'ulid'], 'product_category' => ['id'], 'product' => ['id', 'ulid'], 'target_zone' => ['id', 'ulid']]]);

    $ulid = $response->json('data.ulid');

    expect($ulid)->toHaveLength(26)->and($ulid)->toBe(strtolower($ulid));

    $this->getJson("/api/warehouse-putaway-rules/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $ulid)
        ->assertJsonPath('data.target_zone_id', $zone->id);

    $this->putJson("/api/warehouse-putaway-rules/{$ulid}", [
        'priority' => 5,
        'prefer_same_product_bin' => false,
    ])->assertOk()
        ->assertJsonPath('data.priority', 5)
        ->assertJsonPath('data.prefer_same_product_bin', false);

    $this->deleteJson("/api/warehouse-putaway-rules/{$ulid}")->assertNoContent();

    expect(WarehousePutawayRule::query()->where('ulid', $ulid)->exists())->toBeFalse();
});

it('memfilter daftar aturan dan menyembunyikan cabang lain', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    $category = ProductCategory::factory()->create();
    $active = putawayRule($warehouse, ['name' => 'Aturan Aktif', 'priority' => 20, 'product_id' => $product->id]);
    $inactive = putawayRule($warehouse, ['name' => 'Aturan Nonaktif', 'priority' => 10, 'is_active' => false]);

    [, $otherBranch] = putawayCompanyBranch();
    $otherWarehouse = putawayWarehouse($otherBranch);
    putawayRule($otherWarehouse, ['name' => 'Aturan Cabang Lain']);

    Sanctum::actingAs(putawayUser($branch));

    $this->getJson('/api/warehouse-putaway-rules?per_page=100')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.ulid', $inactive->ulid)
        ->assertJsonPath('data.1.ulid', $active->ulid);

    $this->getJson('/api/warehouse-putaway-rules?' . http_build_query(['is_active' => 1, 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $active->ulid);

    $this->getJson('/api/warehouse-putaway-rules?' . http_build_query(['product_id' => $product->id, 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $active->ulid);

    $this->getJson('/api/warehouse-putaway-rules?' . http_build_query(['search' => 'Nonaktif', 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $inactive->ulid);

    $this->getJson('/api/warehouse-putaway-rules?' . http_build_query(['product_category_id' => $category->id, 'per_page' => 100]))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('menolak FK aturan lintas gudang atau lintas kategori dengan 422', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouseA = putawayWarehouse($branch);
    $warehouseB = putawayWarehouse($branch);
    $zoneB = putawayZone($warehouseB);
    $category = ProductCategory::factory()->create();
    $otherCategory = ProductCategory::factory()->create();
    $product = putawayProduct(['product_category_id' => $category->id]);
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouseA->id,
        'name' => 'Zona Lintas',
        'target_zone_id' => $zoneB->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.putaway_rule_scope_mismatch');

    $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouseA->id,
        'name' => 'Kategori Lintas',
        'product_id' => $product->id,
        'product_category_id' => $otherCategory->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.putaway_rule_scope_mismatch');

    [, $otherBranch] = putawayCompanyBranch();
    $otherWarehouse = putawayWarehouse($otherBranch);

    $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $otherWarehouse->id,
        'name' => 'Gudang Perusahaan Lain',
    ])->assertNotFound();
});

it('menyembunyikan aturan milik perusahaan lain dengan 404', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $rule = putawayRule($warehouse);

    [, $otherBranch] = putawayCompanyBranch();
    $otherWarehouse = putawayWarehouse($otherBranch);
    $otherRule = putawayRule($otherWarehouse);

    Sanctum::actingAs(putawayUser($branch));

    $this->getJson("/api/warehouse-putaway-rules/{$otherRule->ulid}")->assertNotFound();
    $this->putJson("/api/warehouse-putaway-rules/{$otherRule->ulid}", ['name' => 'Bocor'])->assertNotFound();
    $this->deleteJson("/api/warehouse-putaway-rules/{$otherRule->ulid}")->assertNotFound();

    $this->getJson("/api/warehouse-putaway-rules/{$rule->ulid}")->assertOk();
});

it('merekomendasikan bin sesuai prioritas aturan lalu pick_sequence', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    $zoneA = putawayZone($warehouse, ['code' => 'Z-A']);
    $zoneB = putawayZone($warehouse, ['code' => 'Z-B']);
    $binA = putawayBin($zoneA, ['pick_sequence' => 200]);
    $binB = putawayBin($zoneB, ['pick_sequence' => 10]);
    $ruleA = putawayRule($warehouse, ['priority' => 10, 'target_zone_id' => $zoneA->id]);
    $ruleB = putawayRule($warehouse, ['priority' => 20, 'target_zone_id' => $zoneB->id]);
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '2',
    ])->assertOk()
        ->assertJsonPath('data.warehouse.ulid', $warehouse->ulid)
        ->assertJsonPath('data.product.ulid', $product->ulid)
        ->assertJsonPath('data.quantity', '2.0000')
        ->assertJsonPath('data.recommendations.0.bin.ulid', $binA->ulid)
        ->assertJsonPath('data.recommendations.0.rule.ulid', $ruleA->ulid)
        ->assertJsonPath('data.recommendations.1.bin.ulid', $binB->ulid)
        ->assertJsonPath('data.recommendations.1.rule.ulid', $ruleB->ulid);
});

it('menghitung okupansi real-time dari stock movements dan batas max_units', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    $zone = putawayZone($warehouse);
    $fullBin = putawayBin($zone, ['max_units' => '10.0000', 'pick_sequence' => 1]);
    $emptyBin = putawayBin($zone, ['max_units' => '10.0000', 'pick_sequence' => 2]);
    putawayRule($warehouse);
    putawayMovement($warehouse, $fullBin, $product, '9.0000', '1.0000');
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '3',
    ])->assertOk()
        ->assertJsonCount(1, 'data.recommendations')
        ->assertJsonPath('data.recommendations.0.bin.ulid', $emptyBin->ulid)
        ->assertJsonPath('data.recommendations.0.occupancy.units', '0.0000')
        ->assertJsonPath('data.recommendations.0.available.units', '10.0000');

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '2',
    ])->assertOk()
        ->assertJsonPath('data.recommendations.0.bin.ulid', $fullBin->ulid)
        ->assertJsonPath('data.recommendations.0.occupancy.units', '8.0000')
        ->assertJsonPath('data.recommendations.0.available.units', '2.0000');
});

it('menegakkan kapasitas berat dan volume dengan BCMath', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    $zone = putawayZone($warehouse);
    $bin = putawayBin($zone, [
        'max_units' => null,
        'max_weight_kg' => '10.00',
        'max_volume_m3' => '0.5000',
    ]);
    putawayRule($warehouse);
    putawayMovement($warehouse, $bin, $product, '3.0000');
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '2',
        'unit_weight_kg' => '2',
        'unit_volume_m3' => '0.1',
    ])->assertOk()
        ->assertJsonPath('data.recommendations.0.occupancy.weight_kg', '6.0000')
        ->assertJsonPath('data.recommendations.0.available.weight_kg', '4.0000')
        ->assertJsonPath('data.recommendations.0.occupancy.volume_m3', '0.300000')
        ->assertJsonPath('data.recommendations.0.available.volume_m3', '0.200000');

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '3',
        'unit_weight_kg' => '2',
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.putaway_no_capacity');

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '3',
        'unit_volume_m3' => '0.1',
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.putaway_no_capacity');
});

it('menghormati zona suhu dan tipe bin target aturan', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    $ambient = putawayZone($warehouse, ['temperature_class' => 'ambient']);
    $chilled = putawayZone($warehouse, ['temperature_class' => 'chilled']);
    putawayBin($ambient);
    $chilledBin = putawayBin($chilled);
    putawayRule($warehouse, ['required_temperature_class' => 'chilled']);
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertOk()
        ->assertJsonCount(1, 'data.recommendations')
        ->assertJsonPath('data.recommendations.0.bin.ulid', $chilledBin->ulid)
        ->assertJsonPath('data.recommendations.0.bin.zone.temperature_class', 'chilled');

    $warehouseB = putawayWarehouse($branch);
    $zoneB = putawayZone($warehouseB);
    putawayBin($zoneB, ['bin_type' => 'storage']);
    $pickBin = putawayBin($zoneB, ['bin_type' => 'pick_face']);
    putawayRule($warehouseB, ['target_bin_type' => 'pick_face']);

    $this->postJson("/api/warehouses/{$warehouseB->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertOk()
        ->assertJsonCount(1, 'data.recommendations')
        ->assertJsonPath('data.recommendations.0.bin.ulid', $pickBin->ulid);
});

it('mengutamakan afinitas produk dan lot lalu pick_sequence', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    $zone = putawayZone($warehouse);
    $emptyBin = putawayBin($zone, ['pick_sequence' => 60]);
    $productBin = putawayBin($zone, ['pick_sequence' => 50]);
    putawayMovement($warehouse, $productBin, $product, '4.0000');
    putawayRule($warehouse, ['prefer_same_product_bin' => true]);
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertOk()
        ->assertJsonPath('data.recommendations.0.bin.ulid', $productBin->ulid)
        ->assertJsonPath('data.recommendations.0.affinity.same_product', true)
        ->assertJsonPath('data.recommendations.0.affinity.score', 1)
        ->assertJsonPath('data.recommendations.1.bin.ulid', $emptyBin->ulid);

    $lot = ProductLot::factory()->create([
        'branch_id' => $warehouse->branch_id,
        'company_id' => $warehouse->company_id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-AFFINITY-01',
    ]);
    $otherLot = ProductLot::factory()->create([
        'branch_id' => $warehouse->branch_id,
        'company_id' => $warehouse->company_id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-AFFINITY-02',
    ]);
    $lotBin = putawayBin($zone, ['pick_sequence' => 90]);
    $otherLotBin = putawayBin($zone, ['pick_sequence' => 2]);
    $lotMovement = putawayMovement($warehouse, $lotBin, $product, '3.0000');
    $otherMovement = putawayMovement($warehouse, $otherLotBin, $product, '3.0000');
    StockMovementLot::query()->create([
        'stock_movement_id' => $lotMovement->id,
        'product_lot_id' => $lot->id,
        'quantity' => '3.0000',
        'unit_cost' => '0',
    ]);
    StockMovementLot::query()->create([
        'stock_movement_id' => $otherMovement->id,
        'product_lot_id' => $otherLot->id,
        'quantity' => '3.0000',
        'unit_cost' => '0',
    ]);
    putawayRule($warehouse, ['priority' => 5, 'prefer_same_lot_bin' => true]);

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
        'product_lot_id' => $lot->id,
    ])->assertOk()
        ->assertJsonPath('data.recommendations.0.bin.ulid', $lotBin->ulid)
        ->assertJsonPath('data.recommendations.0.affinity.same_lot', true)
        ->assertJsonPath('data.recommendations.0.affinity.score', 2)
        ->assertJsonPath('data.recommendations.1.bin.ulid', $otherLotBin->ulid);
});

it('mengabaikan aturan nonaktif, bin nonaktif, dan bin tanpa izin putaway', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    $zone = putawayZone($warehouse);
    putawayBin($zone, ['is_active' => false, 'pick_sequence' => 1]);
    putawayBin($zone, ['is_putaway_allowed' => false, 'pick_sequence' => 2]);
    $allowed = putawayBin($zone, ['pick_sequence' => 3]);
    putawayRule($warehouse, ['is_active' => false, 'priority' => 1]);
    putawayRule($warehouse, ['priority' => 10]);
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertOk()
        ->assertJsonCount(1, 'data.recommendations')
        ->assertJsonPath('data.recommendations.0.bin.ulid', $allowed->ulid);
});

it('mengembalikan error_code stabil saat aturan, kapasitas, atau lot tidak cocok', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    $zone = putawayZone($warehouse);
    putawayBin($zone, ['max_units' => '1.0000']);
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.putaway_rule_not_found');

    putawayRule($warehouse);

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '2',
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.putaway_no_capacity');

    $otherWarehouse = putawayWarehouse($branch);
    $lot = ProductLot::factory()->create([
        'branch_id' => $otherWarehouse->branch_id,
        'company_id' => $otherWarehouse->company_id,
        'product_id' => $product->id,
        'warehouse_id' => $otherWarehouse->id,
    ]);

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
        'product_lot_id' => $lot->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.putaway_lot_mismatch');

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '0',
    ])->assertUnprocessable()->assertJsonValidationErrors('quantity');
});

it('menolak gudang rekomendasi lintas perusahaan atau cabang dengan 404', function () {
    [, $branch] = putawayCompanyBranch();
    $product = putawayProduct();
    Sanctum::actingAs(putawayUser($branch));

    [, $otherBranch] = putawayCompanyBranch();
    $otherWarehouse = putawayWarehouse($otherBranch);
    putawayRule($otherWarehouse);

    $this->postJson("/api/warehouses/{$otherWarehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertNotFound();

    $sameCompanyOtherBranch = Branch::factory()->create(['company_id' => $branch->company_id]);
    $otherBranchWarehouse = putawayWarehouse($sameCompanyOtherBranch);
    putawayRule($otherBranchWarehouse);

    $this->postJson("/api/warehouses/{$otherBranchWarehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertNotFound();
});

it('menolak hapus zona yang masih dirujuk aturan putaway', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $zone = putawayZone($warehouse);
    putawayRule($warehouse, ['target_zone_id' => $zone->id]);
    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['warehouse_location', 'warehouse_location.delete']));

    $this->deleteJson("/api/warehouse-zones/{$zone->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.location_in_use');

    expect(WarehouseZone::query()->whereKey($zone->id)->exists())->toBeTrue();
});

it('membatasi jumlah rekomendasi sesuai parameter limit', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    $zone = putawayZone($warehouse);

    foreach ([1, 2, 3, 4] as $sequence) {
        putawayBin($zone, ['pick_sequence' => $sequence]);
    }

    putawayRule($warehouse);
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
        'limit' => 2,
    ])->assertOk()->assertJsonCount(2, 'data.recommendations');
});

it('mewajibkan permission warehouse_putaway_rule untuk baca, tulis, dan rekomendasi', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $product = putawayProduct();
    putawayRule($warehouse);
    putawayBin(putawayZone($warehouse));

    Sanctum::actingAs(createTestUserWithPermissions([]));

    $this->getJson('/api/warehouse-putaway-rules')->assertForbidden();
    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertForbidden();

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['warehouse_putaway_rule']));

    $this->getJson('/api/warehouse-putaway-rules')->assertOk();
    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'quantity' => '1',
    ])->assertOk();

    $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouse->id,
        'name' => 'Tanpa Izin Tulis',
    ])->assertForbidden();
});

it('menolak produk perusahaan lain walau kategori produk kosong (422, anti-IDOR)', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $foreignCompany = Company::factory()->create();
    $foreignProduct = Product::factory()->create([
        'status' => 'active',
        'company_id' => $foreignCompany->id,
        'branch_id' => null,
    ]);
    Sanctum::actingAs(putawayUser($branch));

    // `product_category_id` tidak dikirim (null): sebelumnya validasi kategori dilewati sehingga
    // `product_id` milik perusahaan lain lolos. Sekarang kepemilikan produk selalu diperiksa.
    $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouse->id,
        'name' => 'Produk Lintas Perusahaan',
        'product_id' => $foreignProduct->id,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.putaway_rule_scope_mismatch');

    expect(WarehousePutawayRule::query()->where('name', 'Produk Lintas Perusahaan')->exists())->toBeFalse();
});

it('memberi respons identik untuk id tak ada vs milik perusahaan lain', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $rule = putawayRule($warehouse);
    $product = putawayProduct();

    [, $otherBranch] = putawayCompanyBranch();
    $foreignWarehouse = putawayWarehouse($otherBranch);
    $foreignZone = putawayZone($foreignWarehouse);
    $foreignCompany = Company::factory()->create();
    $foreignProduct = Product::factory()->create([
        'status' => 'active',
        'company_id' => $foreignCompany->id,
        'branch_id' => null,
    ]);
    $foreignLot = ProductLot::factory()->create([
        'branch_id' => $otherBranch->id,
        'company_id' => $otherBranch->company_id,
        'product_id' => $product->id,
        'warehouse_id' => $foreignWarehouse->id,
    ]);

    Sanctum::actingAs(putawayUser($branch));

    $missingId = 999999;

    // store: warehouse tidak ada vs perusahaan lain -> 404 identik (bukan 422 `exists`).
    $this->postJson('/api/warehouse-putaway-rules', ['warehouse_id' => $missingId, 'name' => 'Gudang Hilang'])
        ->assertNotFound();
    $this->postJson('/api/warehouse-putaway-rules', ['warehouse_id' => $foreignWarehouse->id, 'name' => 'Gudang Lintas'])
        ->assertNotFound();

    // store: produk tidak ada vs perusahaan lain -> 422 identik.
    $missingProduct = $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouse->id,
        'name' => 'Produk Hilang',
        'product_id' => $missingId,
    ]);
    $foreignProductResponse = $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouse->id,
        'name' => 'Produk Lintas',
        'product_id' => $foreignProduct->id,
    ]);
    expect($missingProduct->status())->toBe(422)
        ->and($foreignProductResponse->status())->toBe(422)
        ->and($missingProduct->json('error_code'))->toBe($foreignProductResponse->json('error_code'))
        ->and($missingProduct->json('error_code'))->toBe('wms.putaway_rule_scope_mismatch');

    // store: zona target tidak ada vs perusahaan lain -> 422 identik.
    $missingZone = $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouse->id,
        'name' => 'Zona Hilang',
        'target_zone_id' => $missingId,
    ]);
    $foreignZoneResponse = $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouse->id,
        'name' => 'Zona Lintas',
        'target_zone_id' => $foreignZone->id,
    ]);
    expect($missingZone->status())->toBe(422)
        ->and($foreignZoneResponse->status())->toBe(422)
        ->and($missingZone->json('error_code'))->toBe($foreignZoneResponse->json('error_code'));

    // update: produk tidak ada vs perusahaan lain -> 422 identik.
    $missingUpdate = $this->putJson("/api/warehouse-putaway-rules/{$rule->ulid}", ['product_id' => $missingId]);
    $foreignUpdate = $this->putJson("/api/warehouse-putaway-rules/{$rule->ulid}", ['product_id' => $foreignProduct->id]);
    expect($missingUpdate->status())->toBe(422)
        ->and($foreignUpdate->status())->toBe(422)
        ->and($missingUpdate->json('error_code'))->toBe($foreignUpdate->json('error_code'));

    // recommend: produk tidak ada vs perusahaan lain -> 404 identik.
    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $missingId,
        'quantity' => '1',
    ])->assertNotFound();
    $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $foreignProduct->id,
        'quantity' => '1',
    ])->assertNotFound();

    // recommend: lot tidak ada vs gudang/produk lain -> 422 identik.
    $missingLot = $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'product_lot_id' => $missingId,
        'quantity' => '1',
    ]);
    $foreignLotResponse = $this->postJson("/api/warehouses/{$warehouse->ulid}/putaway-recommendations", [
        'product_id' => $product->id,
        'product_lot_id' => $foreignLot->id,
        'quantity' => '1',
    ]);
    expect($missingLot->status())->toBe(422)
        ->and($foreignLotResponse->status())->toBe(422)
        ->and($missingLot->json('error_code'))->toBe($foreignLotResponse->json('error_code'))
        ->and($missingLot->json('error_code'))->toBe('wms.putaway_lot_mismatch');
});

it('menolak payload tidak valid ke record cabang lain dengan 404 sebelum validasi', function () {
    [, $branch] = putawayCompanyBranch();
    $otherBranch = Branch::factory()->create(['company_id' => $branch->company_id]);
    $otherWarehouse = putawayWarehouse($otherBranch);
    $otherRule = putawayRule($otherWarehouse);
    Sanctum::actingAs(putawayUser($branch));

    // `warehouse_id` bukan integer: bila validasi jalan lebih dulu hasilnya 422. Kontrak 404
    // (record route-bound cabang lain) harus menang sebelum validasi.
    $this->putJson("/api/warehouse-putaway-rules/{$otherRule->ulid}", ['warehouse_id' => 'bukan-angka'])
        ->assertNotFound();

    $this->getJson("/api/warehouse-putaway-rules/{$otherRule->ulid}")->assertNotFound();

    // Gudang cabang lain dengan payload tidak valid -> tetap 404, bukan 422 validasi.
    $this->postJson("/api/warehouses/{$otherWarehouse->ulid}/putaway-recommendations", [
        'product_id' => 'bukan-angka',
        'quantity' => '1',
    ])->assertNotFound();
});

it('menolak memindah gudang zona yang masih dirujuk aturan putaway', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouseA = putawayWarehouse($branch);
    $warehouseB = putawayWarehouse($branch);
    $zone = putawayZone($warehouseA);
    putawayRule($warehouseA, ['target_zone_id' => $zone->id]);
    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['warehouse_location', 'warehouse_location.edit']));

    $this->putJson("/api/warehouse-zones/{$zone->ulid}", [
        'name' => 'Zona Dipindah',
        'warehouse_id' => $warehouseB->id,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.location_in_use');

    expect((int) WarehouseZone::query()->whereKey($zone->id)->value('warehouse_id'))->toBe($warehouseA->id);
});

it('menolak product_category_id yang tidak ada saat product_id kosong pada store dan update (422)', function () {
    [, $branch] = putawayCompanyBranch();
    $warehouse = putawayWarehouse($branch);
    $rule = putawayRule($warehouse);
    Sanctum::actingAs(putawayUser($branch));

    $this->postJson('/api/warehouse-putaway-rules', [
        'warehouse_id' => $warehouse->id,
        'name' => 'Kategori Tidak Ada',
        'product_category_id' => 999999,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.putaway_rule_scope_mismatch');

    $this->putJson("/api/warehouse-putaway-rules/{$rule->ulid}", [
        'product_category_id' => 999999,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.putaway_rule_scope_mismatch');

    $this->putJson("/api/warehouse-putaway-rules/{$rule->ulid}", [
        'product_id' => null,
        'product_category_id' => 999999,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.putaway_rule_scope_mismatch');

    expect(WarehousePutawayRule::query()->where('name', 'Kategori Tidak Ada')->exists())->toBeFalse()
        ->and($rule->fresh()->product_category_id)->toBeNull();
});

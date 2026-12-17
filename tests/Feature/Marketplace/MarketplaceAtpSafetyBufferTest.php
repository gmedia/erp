<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\DeliveryOrderItem;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use App\Models\WmsPickReservation;
use App\Services\Inventory\AvailableToPromiseCalculator;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use App\Services\Marketplace\MarketplaceStockSyncService;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeMarketplaceAdapter;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('marketplace');

/**
 * @return array{0: Company, 1: Branch}
 */
function marketplaceAtpCompanyBranch(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

/**
 * @return array{0: Company, 1: Branch}
 */
function marketplaceAtpApiWorld(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function marketplaceAtpConnection(Branch $branch, array $overrides = []): MarketplaceConnection
{
    return MarketplaceConnection::factory()->forBranch($branch)->create(array_merge([
        'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
        'name' => 'Toko ATP ' . uniqid(),
    ], $overrides));
}

function marketplaceAtpProduct(Branch $branch): Product
{
    return Product::factory()->create([
        'branch_id' => $branch->id,
        'type' => 'finished_good',
        'status' => 'active',
        'selling_price' => 100000,
    ]);
}

function marketplaceAtpMovement(
    Company $company,
    Warehouse $warehouse,
    Product $product,
    string $balance,
): StockMovement {
    return StockMovement::factory()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $balance,
        'quantity_out' => '0.0000',
        'balance_after' => $balance,
        'unit_cost' => '1000.0000',
        'average_cost_after' => '1000.0000',
        'moved_at' => Carbon::now(),
        'created_by' => null,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function marketplaceAtpMapping(
    MarketplaceConnection $connection,
    Product $product,
    array $overrides = [],
): MarketplaceProductMapping {
    return MarketplaceProductMapping::factory()->forConnection($connection)->create(array_merge([
        'product_id' => $product->id,
        'external_product_id' => 'MP-' . uniqid(),
        'external_sku' => 'SKU-' . uniqid(),
    ], $overrides));
}

function marketplaceAtpBindAdapter(FakeMarketplaceAdapter $adapter): void
{
    $manager = app(MarketplaceAdapterManager::class);
    $manager->extend(
        MarketplaceConnection::PROVIDER_SHOPEE,
        fn (Container $container): MarketplaceAdapter => $adapter,
    );
    app()->instance(MarketplaceAdapterManager::class, $manager);
}

function marketplaceAtpPush(MarketplaceConnection $connection): FakeMarketplaceAdapter
{
    $adapter = new FakeMarketplaceAdapter;
    marketplaceAtpBindAdapter($adapter);

    app(MarketplaceStockSyncService::class)->sync($connection);

    return $adapter;
}

function marketplaceAtpWmsReservation(
    Company $company,
    Warehouse $warehouse,
    WarehouseBin $bin,
    Product $product,
    string $quantity,
    ?DeliveryOrderItem $deliveryOrderItem = null,
): WmsPickReservation {
    $wave = WarehousePickWave::query()->create([
        'company_id' => $company->id,
        'warehouse_id' => $warehouse->id,
        'wave_number' => 'WAVE-' . strtoupper(uniqid()),
        'status' => WarehousePickWave::STATUS_RELEASED,
        'picking_mode' => WarehousePickWave::PICKING_MODE_WAVE,
        'created_by_user_id' => User::factory()->create()->id,
    ]);

    $task = WarehousePickTask::query()->create([
        'company_id' => $company->id,
        'warehouse_pick_wave_id' => $wave->id,
        'delivery_order_id' => $deliveryOrderItem?->delivery_order_id,
        'delivery_order_item_id' => $deliveryOrderItem?->id,
        'product_id' => $product->id,
        'product_lot_id' => null,
        'source_bin_id' => $bin->id,
        'pick_sequence' => 10,
        'requested_qty' => $quantity,
        'picked_qty' => '0.0000',
        'status' => WarehousePickTask::STATUS_PENDING,
    ]);

    return WmsPickReservation::query()->create([
        'company_id' => $company->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_bin_id' => $bin->id,
        'product_id' => $product->id,
        'product_lot_id' => null,
        'warehouse_pick_wave_id' => $wave->id,
        'warehouse_pick_task_id' => $task->id,
        'reserved_qty' => $quantity,
        'fulfilled_qty' => '0.0000',
        'status' => WmsPickReservation::STATUS_ACTIVE,
    ]);
}

function marketplaceAtpFullUser(): User
{
    return createTestUserWithPermissions([
        'marketplace_connection',
        'marketplace_connection.create',
        'marketplace_connection.edit',
        'marketplace_connection.delete',
        'marketplace_connection.sync',
        'view_all_branches',
    ]);
}

function marketplaceAtpBranchUser(int $branchId): User
{
    return CreatesBranchScopedUser::make(
        $branchId,
        ['marketplace_connection'],
        [
            'marketplace_connection.create',
            'marketplace_connection.edit',
            'marketplace_connection.delete',
            'marketplace_connection.sync',
        ],
    );
}

describe('MarketplaceStockSyncService ATP & safety buffer', function () {
    it('menjumlahkan ATP lintas gudang lalu mengurangi buffer koneksi satu kali', function () {
        [$company, $branch] = marketplaceAtpCompanyBranch();
        $connection = marketplaceAtpConnection($branch, ['safety_buffer_qty' => '5.0000']);
        $product = marketplaceAtpProduct($branch);
        $mapping = marketplaceAtpMapping($connection, $product);
        $warehouseA = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $warehouseB = Warehouse::factory()->create(['branch_id' => $branch->id]);

        marketplaceAtpMovement($company, $warehouseA, $product, '100.0000');
        marketplaceAtpMovement($company, $warehouseB, $product, '50.0000');

        $adapter = marketplaceAtpPush($connection);

        expect($adapter->stockPushes)->toHaveCount(1)
            ->and($adapter->stockPushes[0]['mapping']->id)->toBe($mapping->id)
            ->and($adapter->stockPushes[0]['stock'])->toBe(145);
    });

    it('mengurangi hold SO aktif dan hold WMS tertaut tanpa pengurangan ganda pada baris SO sama', function () {
        [$company, $branch, , $warehouse, $binA] = wmsPickFixture();
        $connection = marketplaceAtpConnection($branch);
        $product = marketplaceAtpProduct($branch);
        marketplaceAtpMapping($connection, $product);

        marketplaceAtpMovement($company, $warehouse, $product, '20.0000');

        [$deliveryOrder, $deliveryItems] = wmsPickDeliveryOrder(
            $company,
            $branch,
            $warehouse,
            [$product->id => '10.00'],
        );
        $deliveryItem = $deliveryItems[0];

        StockReservation::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'sales_order_id' => $deliveryOrder->sales_order_id,
            'sales_order_item_id' => $deliveryItem->sales_order_item_id,
            'reserved_qty' => '10.00',
            'fulfilled_qty' => '0.00',
            'released_qty' => '0.00',
            'status' => StockReservation::STATUS_ACTIVE,
            'expires_at' => null,
        ]);
        marketplaceAtpWmsReservation($company, $warehouse, $binA, $product, '10.0000', $deliveryItem);

        $adapter = marketplaceAtpPush($connection);

        expect($adapter->stockPushes)->toHaveCount(1)
            ->and($adapter->stockPushes[0]['stock'])->toBe(10);
    });

    it('menjumlahkan hold SO aktif dengan hold WMS tidak tertaut', function () {
        [$company, $branch, , $warehouse, $binA] = wmsPickFixture();
        $connection = marketplaceAtpConnection($branch);
        $product = marketplaceAtpProduct($branch);
        marketplaceAtpMapping($connection, $product);

        marketplaceAtpMovement($company, $warehouse, $product, '20.0000');

        [$order, $items] = wmsPickSalesOrder($company, $branch, $warehouse, [$product->id => '5.00']);
        StockReservation::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'sales_order_id' => $order->id,
            'sales_order_item_id' => $items[$product->id]->id,
            'reserved_qty' => '5.00',
            'fulfilled_qty' => '0.00',
            'released_qty' => '0.00',
            'status' => StockReservation::STATUS_ACTIVE,
            'expires_at' => null,
        ]);
        marketplaceAtpWmsReservation($company, $warehouse, $binA, $product, '4.0000');

        $adapter = marketplaceAtpPush($connection);

        expect($adapter->stockPushes)->toHaveCount(1)
            ->and($adapter->stockPushes[0]['stock'])->toBe(11);
    });

    it('menghormati override buffer per pemetaan termasuk buffer lebih tinggi dan nol eksplisit', function () {
        [$company, $branch] = marketplaceAtpCompanyBranch();
        $connection = marketplaceAtpConnection($branch, ['safety_buffer_qty' => '5.0000']);
        $product = marketplaceAtpProduct($branch);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);

        marketplaceAtpMapping($connection, $product, [
            'external_product_id' => 'MP-INHERIT',
            'safety_buffer_qty' => null,
        ]);
        marketplaceAtpMapping($connection, $product, [
            'external_product_id' => 'MP-HIGHER',
            'safety_buffer_qty' => '8.0000',
        ]);
        marketplaceAtpMapping($connection, $product, [
            'external_product_id' => 'MP-ZERO',
            'safety_buffer_qty' => '0.0000',
        ]);

        marketplaceAtpMovement($company, $warehouse, $product, '20.0000');

        $adapter = marketplaceAtpPush($connection);
        $pushed = collect($adapter->stockPushes)->keyBy(
            static fn (array $push): string => (string) $push['mapping']->external_product_id,
        );

        expect($adapter->stockPushes)->toHaveCount(3)
            ->and($pushed['MP-INHERIT']['stock'])->toBe(15)
            ->and($pushed['MP-HIGHER']['stock'])->toBe(12)
            ->and($pushed['MP-ZERO']['stock'])->toBe(20);
    });

    it('memakai buffer masing-masing untuk produk sama pada koneksi berbeda', function () {
        [$company, $branch] = marketplaceAtpCompanyBranch();
        $connectionA = marketplaceAtpConnection($branch, ['safety_buffer_qty' => '5.0000']);
        $connectionB = marketplaceAtpConnection($branch, ['safety_buffer_qty' => '5.0000']);
        $product = marketplaceAtpProduct($branch);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);

        marketplaceAtpMapping($connectionA, $product);
        marketplaceAtpMapping($connectionB, $product, ['safety_buffer_qty' => '0.0000']);
        marketplaceAtpMovement($company, $warehouse, $product, '20.0000');

        $adapterA = marketplaceAtpPush($connectionA);
        $adapterB = marketplaceAtpPush($connectionB);

        expect($adapterA->stockPushes[0]['stock'])->toBe(15)
            ->and($adapterB->stockPushes[0]['stock'])->toBe(20);
    });

    it('membulatkan ke bawah ATP pecahan dan membatasi hasil negatif ke nol', function () {
        [$company, $branch] = marketplaceAtpCompanyBranch();
        $connection = marketplaceAtpConnection($branch, ['safety_buffer_qty' => '2.2000']);
        $largeBufferConnection = marketplaceAtpConnection($branch, ['safety_buffer_qty' => '15.0000']);
        $product = marketplaceAtpProduct($branch);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);

        marketplaceAtpMapping($connection, $product);
        marketplaceAtpMapping($largeBufferConnection, $product);
        marketplaceAtpMovement($company, $warehouse, $product, '12.9500');

        $adapter = marketplaceAtpPush($connection);
        $clampedAdapter = marketplaceAtpPush($largeBufferConnection);

        expect($adapter->stockPushes[0]['stock'])->toBe(10)
            ->and($clampedAdapter->stockPushes[0]['stock'])->toBe(0);
    });

    it('mengembalikan peta ATP desimal skala 4 dan mempertahankan API float', function () {
        [$company, $branch] = marketplaceAtpCompanyBranch();
        $product = marketplaceAtpProduct($branch);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        marketplaceAtpMovement($company, $warehouse, $product, '12.9500');
        $calculator = app(AvailableToPromiseCalculator::class);

        $decimalMap = $calculator->availableToPromiseDecimalMap(
            $company->id,
            $warehouse->id,
            [$product->id],
            [$product->id => '2.2000'],
        );
        $floatMap = $calculator->availableToPromiseMap(
            $company->id,
            $warehouse->id,
            [$product->id],
            [$product->id => '2.2000'],
        );

        expect($calculator->availableToPromiseDecimalMap($company->id, $warehouse->id, []))->toBe([])
            ->and($decimalMap)->toBe([$product->id => '10.7500'])
            ->and($floatMap)->toBe([$product->id => 10.75])
            ->and($calculator->availableToPromise($company->id, $warehouse->id, $product->id, '2.2000'))
            ->toBe(10.75);
    });

    it('menghitung stok kosong saat pemetaan kosong', function () {
        [$company, $branch] = marketplaceAtpCompanyBranch();
        $connection = marketplaceAtpConnection($branch);
        $product = marketplaceAtpProduct($branch);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        marketplaceAtpMovement($company, $warehouse, $product, '10.0000');
        marketplaceAtpMapping($connection, $product, ['is_active' => false]);

        $adapter = marketplaceAtpPush($connection);

        expect($adapter->stockPushes)->toBe([]);
    });
});

describe('API safety_buffer_qty marketplace', function () {
    it('menyimpan, mengembalikan, menghapus, dan memvalidasi safety_buffer_qty koneksi serta pemetaan', function () {
        [, $branch] = marketplaceAtpApiWorld();
        Sanctum::actingAs(marketplaceAtpFullUser());

        $createdConnection = postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Buffer API',
            'branch_id' => $branch->id,
            'safety_buffer_qty' => '2.5000',
        ])->assertCreated()
            ->assertJsonPath('data.safety_buffer_qty', '2.5000');

        $connection = MarketplaceConnection::query()
            ->where('ulid', $createdConnection->json('data.ulid'))
            ->firstOrFail();

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_TOKOPEDIA,
            'name' => 'Toko Default Buffer',
            'branch_id' => $branch->id,
        ])->assertCreated()
            ->assertJsonPath('data.safety_buffer_qty', '0.0000');

        putJson("/api/marketplace/connections/{$connection->ulid}", [
            'safety_buffer_qty' => '4.7500',
        ])->assertOk()
            ->assertJsonPath('data.safety_buffer_qty', '4.7500');

        expect($connection->fresh()->safety_buffer_qty)->toBe('4.7500');

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Buffer Negatif',
            'branch_id' => $branch->id,
            'safety_buffer_qty' => -1,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('safety_buffer_qty');

        putJson("/api/marketplace/connections/{$connection->ulid}", [
            'safety_buffer_qty' => -1,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('safety_buffer_qty');

        $product = marketplaceAtpProduct($branch);

        $createdMapping = postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-API-001',
            'safety_buffer_qty' => '1.2500',
        ])->assertCreated()
            ->assertJsonPath('data.safety_buffer_qty', '1.2500');

        $mapping = MarketplaceProductMapping::query()
            ->where('ulid', $createdMapping->json('data.ulid'))
            ->firstOrFail();

        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-API-002',
        ])->assertCreated()
            ->assertJsonPath('data.safety_buffer_qty', null);

        putJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$mapping->ulid}", [
            'safety_buffer_qty' => '0.0000',
        ])->assertOk()
            ->assertJsonPath('data.safety_buffer_qty', '0.0000');

        patchJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$mapping->ulid}", [
            'external_sku' => 'SKU-API-PATCH',
        ])->assertOk()
            ->assertJsonPath('data.external_sku', 'SKU-API-PATCH')
            ->assertJsonPath('data.safety_buffer_qty', '0.0000');

        putJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$mapping->ulid}", [
            'safety_buffer_qty' => null,
        ])->assertOk()
            ->assertJsonPath('data.safety_buffer_qty', null);

        expect($mapping->fresh()->safety_buffer_qty)->toBeNull();

        putJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$mapping->ulid}", [
            'safety_buffer_qty' => -1,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('safety_buffer_qty');
    });

    it('menegakkan isolasi perusahaan dan cabang pada mutasi safety_buffer_qty', function () {
        [$company, $ownBranch] = marketplaceAtpApiWorld();
        $foreignBranch = Branch::factory()->create(['company_id' => $company->id]);
        $foreignCompany = Company::factory()->create(['is_default' => false]);
        $foreignCompanyBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);

        $ownConnection = marketplaceAtpConnection($ownBranch, ['safety_buffer_qty' => '1.0000']);
        $otherBranchConnection = marketplaceAtpConnection($foreignBranch, ['safety_buffer_qty' => '2.0000']);
        $otherCompanyConnection = marketplaceAtpConnection($foreignCompanyBranch, ['safety_buffer_qty' => '3.0000']);
        $ownProduct = marketplaceAtpProduct($ownBranch);
        $ownMapping = marketplaceAtpMapping($ownConnection, $ownProduct, ['safety_buffer_qty' => '1.5000']);

        Sanctum::actingAs(marketplaceAtpBranchUser($ownBranch->id));

        putJson("/api/marketplace/connections/{$otherBranchConnection->ulid}", [
            'safety_buffer_qty' => '9.0000',
        ])->assertNotFound();

        putJson("/api/marketplace/connections/{$otherCompanyConnection->ulid}", [
            'safety_buffer_qty' => '9.0000',
        ])->assertForbidden();

        postJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/product-mappings", [
            'product_id' => $ownProduct->id,
            'external_product_id' => 'MP-CABANG-LAIN',
            'safety_buffer_qty' => '9.0000',
        ])->assertNotFound();

        putJson("/api/marketplace/connections/{$ownConnection->ulid}", [
            'safety_buffer_qty' => '4.2500',
        ])->assertOk()
            ->assertJsonPath('data.safety_buffer_qty', '4.2500');

        putJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings/{$ownMapping->ulid}", [
            'safety_buffer_qty' => '2.7500',
        ])->assertOk()
            ->assertJsonPath('data.safety_buffer_qty', '2.7500');

        expect($ownConnection->fresh()->safety_buffer_qty)->toBe('4.2500')
            ->and($ownMapping->fresh()->safety_buffer_qty)->toBe('2.7500')
            ->and($otherBranchConnection->fresh()->safety_buffer_qty)->toBe('2.0000')
            ->and($otherCompanyConnection->fresh()->safety_buffer_qty)->toBe('3.0000');
    });
});

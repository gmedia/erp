<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeMarketplaceAdapter;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('marketplace');

/**
 * @param  array<int, string>  $extraPermissions
 */
function marketplaceSyncApiFullUser(array $extraPermissions = []): User
{
    return createTestUserWithPermissions([
        'marketplace_connection',
        'marketplace_connection.create',
        'marketplace_connection.edit',
        'marketplace_connection.delete',
        'marketplace_connection.sync',
        'view_all_branches',
        ...$extraPermissions,
    ]);
}

function marketplaceSyncApiViewUser(): User
{
    return createTestUserWithPermissions(['marketplace_connection', 'view_all_branches']);
}

/**
 * @param  array<int, string>  $basePermissions
 * @param  array<int, string>  $extraPermissions
 */
function marketplaceSyncApiBranchUser(
    int $branchId,
    array $basePermissions = ['marketplace_connection'],
    array $extraPermissions = [
        'marketplace_connection.create',
        'marketplace_connection.edit',
        'marketplace_connection.delete',
        'marketplace_connection.sync',
    ],
): User {
    return CreatesBranchScopedUser::make($branchId, $basePermissions, $extraPermissions);
}

/**
 * @return array{0: Company, 1: Branch}
 */
function marketplaceSyncApiWorld(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

/**
 * @return array{0: Company, 1: Branch, 2: MarketplaceConnection, 3: Product, 4: MarketplaceProductMapping}
 */
function marketplaceSyncApiConnectionWithMapping(array $connectionOverrides = []): array
{
    [$company, $branch] = marketplaceSyncApiWorld();
    $connection = MarketplaceConnection::factory()->forBranch($branch)->create(array_merge([
        'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
        'name' => 'Toko ' . uniqid(),
    ], $connectionOverrides));
    $product = Product::factory()->create([
        'branch_id' => $branch->id,
        'selling_price' => 150000,
    ]);
    $mapping = MarketplaceProductMapping::factory()->forConnection($connection)->create([
        'product_id' => $product->id,
        'external_product_id' => 'MP-0001',
        'external_sku' => 'SKU-0001',
    ]);

    return [$company, $branch, $connection, $product, $mapping];
}

function marketplaceSyncApiBindAdapter(string $provider, FakeMarketplaceAdapter $adapter): void
{
    $manager = app(MarketplaceAdapterManager::class);
    $manager->extend($provider, fn (Container $container): MarketplaceAdapter => $adapter);
    app()->instance(MarketplaceAdapterManager::class, $manager);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function marketplaceSyncApiOrder(array $overrides = []): array
{
    return array_merge([
        'external_order_id' => 'MKT-API-0001',
        'external_status' => 'paid',
        'ordered_at' => '2027-03-05',
        'customer' => [
            'external_customer_id' => 'CUST-MKT-001',
            'name' => 'Siti Aminah',
            'email' => 'siti.aminah@example.com',
            'phone' => '081298765432',
            'address' => 'Jl. Sudirman No. 2',
        ],
        'items' => [[
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
            'quantity' => 1,
            'unit_price' => 150000,
        ]],
    ], $overrides);
}

describe('log sinkronisasi marketplace API', function () {
    it('memfilter log berdasarkan arah, status, jenis entitas, dan mempaginasi', function () {
        [, $branch] = marketplaceSyncApiWorld();
        $connection = MarketplaceConnection::factory()->forBranch($branch)->create([
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Log ' . uniqid(),
        ]);
        $otherConnection = MarketplaceConnection::factory()->forBranch($branch)->create([
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Log Lain ' . uniqid(),
        ]);

        $inboundSuccess = MarketplaceSyncLog::factory()->forConnection($connection)->create([
            'direction' => MarketplaceSyncLog::DIRECTION_INBOUND,
            'entity_type' => 'order',
            'status' => MarketplaceSyncLog::STATUS_SUCCESS,
            'message' => 'Order imported',
            'created_at' => Carbon::parse('2027-03-05 10:00:00'),
        ]);
        MarketplaceSyncLog::factory()->forConnection($connection)->create([
            'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
            'entity_type' => 'stock',
            'status' => MarketplaceSyncLog::STATUS_FAILED,
            'message' => 'Stock rejected',
            'created_at' => Carbon::parse('2027-03-05 11:00:00'),
        ]);
        MarketplaceSyncLog::factory()->forConnection($connection)->create([
            'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
            'entity_type' => 'price',
            'status' => MarketplaceSyncLog::STATUS_PENDING,
            'message' => 'Price queued',
            'created_at' => Carbon::parse('2027-03-05 12:00:00'),
        ]);
        MarketplaceSyncLog::factory()->forConnection($otherConnection)->create();
        Sanctum::actingAs(marketplaceSyncApiFullUser());

        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs")
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.entity_type', 'price')
            ->assertJsonPath('data.0.created_at', Carbon::parse('2027-03-05 12:00:00')->toIso8601String());

        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs?direction=inbound")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inboundSuccess->id);

        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs?status=failed")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.entity_type', 'stock');

        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs?entity_type=order")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inboundSuccess->id);

        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs?per_page=1&page=2")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.current_page', 2);
    });

    it('membatasi log pada cabang/perusahaan dan izin pengguna', function () {
        [$company, $ownBranch] = marketplaceSyncApiWorld();
        $foreignBranch = Branch::factory()->create(['company_id' => $company->id]);
        $foreignCompany = Company::factory()->create(['is_default' => false]);
        $foreignCompanyBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $ownConnection = MarketplaceConnection::factory()->forBranch($ownBranch)->create();
        $foreignBranchConnection = MarketplaceConnection::factory()->forBranch($foreignBranch)->create();
        $foreignCompanyConnection = MarketplaceConnection::factory()->forBranch($foreignCompanyBranch)->create();

        Sanctum::actingAs(marketplaceSyncApiBranchUser($ownBranch->id));

        getJson("/api/marketplace/connections/{$ownConnection->ulid}/sync-logs")->assertOk();
        getJson("/api/marketplace/connections/{$foreignBranchConnection->ulid}/sync-logs")->assertNotFound();
        getJson("/api/marketplace/connections/{$foreignCompanyConnection->ulid}/sync-logs")->assertForbidden();

        Sanctum::actingAs(createTestUserWithPermissions([]));

        getJson("/api/marketplace/connections/{$ownConnection->ulid}/sync-logs")->assertForbidden();
    });
});

describe('pemicu sinkronisasi marketplace API', function () {
    it('mendorong stok lewat aksi PR2, mencatat log, dan memperbarui last_synced_at', function () {
        [, $branch, $connection, $product] = marketplaceSyncApiConnectionWithMapping();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);

        StockMovement::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'balance_after' => 10,
            'moved_at' => Carbon::now()->subDay(),
        ]);
        StockMovement::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'balance_after' => 40,
            'moved_at' => Carbon::now(),
        ]);

        $adapter = new FakeMarketplaceAdapter;
        marketplaceSyncApiBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);
        Sanctum::actingAs(marketplaceSyncApiFullUser());

        postJson("/api/marketplace/connections/{$connection->ulid}/sync-stock")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.success', 1)
            ->assertJsonPath('data.failed', 0)
            ->assertJsonPath('data.results.0.status', MarketplaceSyncLog::STATUS_SUCCESS)
            ->assertJsonPath('data.results.0.value', 40);

        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($adapter->stockPushes)->toHaveCount(1)
            ->and($adapter->stockPushes[0]['stock'])->toBe(40)
            ->and($log->direction)->toBe(MarketplaceSyncLog::DIRECTION_OUTBOUND)
            ->and($log->entity_type)->toBe('stock')
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_SUCCESS)
            ->and($connection->fresh()->last_synced_at)->not->toBeNull();

        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs?entity_type=stock")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    it('membatasi batch stok lewat limit dan memvalidasi limit', function () {
        [, , $connection, $product] = marketplaceSyncApiConnectionWithMapping();
        MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-0002',
            'external_sku' => 'SKU-0002',
        ]);
        $adapter = new FakeMarketplaceAdapter;
        marketplaceSyncApiBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);
        Sanctum::actingAs(marketplaceSyncApiFullUser());

        postJson("/api/marketplace/connections/{$connection->ulid}/sync-stock", ['limit' => 1])
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        postJson("/api/marketplace/connections/{$connection->ulid}/sync-stock", ['limit' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('limit');

        postJson("/api/marketplace/connections/{$connection->ulid}/sync-stock", ['limit' => 501])
            ->assertStatus(422)
            ->assertJsonValidationErrors('limit');
    });

    it('mendorong harga lewat aksi PR2 dan mencatat log', function () {
        [, , $connection, $product] = marketplaceSyncApiConnectionWithMapping();
        $adapter = new FakeMarketplaceAdapter;
        marketplaceSyncApiBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);
        Sanctum::actingAs(marketplaceSyncApiFullUser());

        postJson("/api/marketplace/connections/{$connection->ulid}/sync-prices")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.success', 1)
            ->assertJsonPath('data.failed', 0)
            ->assertJsonPath('data.results.0.value', 150000);

        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($adapter->pricePushes)->toHaveCount(1)
            ->and($adapter->pricePushes[0]['price'])->toBe(150000.0)
            ->and($log->entity_type)->toBe('price')
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_SUCCESS)
            ->and($log->entity_id)->toBe($connection->productMappings()->firstOrFail()->id);
    });

    it('menarik pesanan lewat aksi PR2, meneruskan opsi, dan mengembalikan ringkasan', function () {
        [, , $connection] = marketplaceSyncApiConnectionWithMapping();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->fetchedOrders = [marketplaceSyncApiOrder()];
        marketplaceSyncApiBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);
        Sanctum::actingAs(marketplaceSyncApiFullUser());

        $response = postJson("/api/marketplace/connections/{$connection->ulid}/sync-orders", [
            'options' => ['status' => 'paid'],
        ])->assertOk()
            ->assertJsonPath('data.fetched', 1)
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.mappings.0.external_order_id', 'MKT-API-0001');

        expect($response->json('data.mappings.0.sales_order_id'))->toBeInt()->toBeGreaterThan(0)
            ->and($adapter->fetchOrdersOptions)->toBe(['status' => 'paid']);

        $log = MarketplaceSyncLog::query()->where('entity_type', 'order')->firstOrFail();

        expect($log->direction)->toBe(MarketplaceSyncLog::DIRECTION_INBOUND)
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_SUCCESS)
            ->and($connection->fresh()->last_synced_at)->not->toBeNull();
    });

    it('mengembalikan 422 marketplace.sync_failed untuk koneksi nonaktif atau provider tanpa adapter', function () {
        [, , $inactive] = marketplaceSyncApiConnectionWithMapping();
        $inactive->update(['is_active' => false]);
        [, , $unsupported] = marketplaceSyncApiConnectionWithMapping([
            'provider' => MarketplaceConnection::PROVIDER_OTHER,
            'name' => 'Toko Lain ' . uniqid(),
        ]);
        $adapter = new FakeMarketplaceAdapter;
        marketplaceSyncApiBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);
        Sanctum::actingAs(marketplaceSyncApiFullUser());

        postJson("/api/marketplace/connections/{$inactive->ulid}/sync-stock")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'marketplace.sync_failed');

        postJson("/api/marketplace/connections/{$unsupported->ulid}/sync-prices")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'marketplace.sync_failed');

        expect(MarketplaceSyncLog::query()->count())->toBe(0);
    });

    it('membatasi pemicu sinkronisasi pada cabang/perusahaan dan izin sync', function () {
        [$company, $ownBranch] = marketplaceSyncApiWorld();
        $foreignBranch = Branch::factory()->create(['company_id' => $company->id]);
        $foreignCompany = Company::factory()->create(['is_default' => false]);
        $foreignCompanyBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $ownConnection = MarketplaceConnection::factory()->forBranch($ownBranch)->create();
        $foreignBranchConnection = MarketplaceConnection::factory()->forBranch($foreignBranch)->create();
        $foreignCompanyConnection = MarketplaceConnection::factory()->forBranch($foreignCompanyBranch)->create();
        $adapter = new FakeMarketplaceAdapter;
        marketplaceSyncApiBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        Sanctum::actingAs(marketplaceSyncApiBranchUser($ownBranch->id));

        postJson("/api/marketplace/connections/{$ownConnection->ulid}/sync-stock")->assertOk();
        postJson("/api/marketplace/connections/{$foreignBranchConnection->ulid}/sync-stock")->assertNotFound();
        postJson("/api/marketplace/connections/{$foreignCompanyConnection->ulid}/sync-stock")->assertForbidden();

        Sanctum::actingAs(marketplaceSyncApiViewUser());

        postJson("/api/marketplace/connections/{$ownConnection->ulid}/sync-stock")->assertForbidden();
        postJson("/api/marketplace/connections/{$ownConnection->ulid}/sync-orders")->assertForbidden();
    });
});

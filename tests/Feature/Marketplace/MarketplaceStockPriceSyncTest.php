<?php

use App\Actions\Marketplace\PushMarketplacePriceAction;
use App\Actions\Marketplace\PushMarketplaceStockAction;
use App\Exceptions\Marketplace\MarketplaceSyncException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use App\Services\Marketplace\MarketplacePriceSyncService;
use App\Services\Marketplace\MarketplaceStockSyncService;
use App\Services\Marketplace\MarketplaceSyncLogger;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeMarketplaceAdapter;

uses(RefreshDatabase::class)->group('marketplace');

/**
 * @param  array<string, mixed>  $connectionOverrides
 * @param  array<string, mixed>  $productOverrides
 * @return array{0: Company, 1: Branch, 2: MarketplaceConnection, 3: Product, 4: MarketplaceProductMapping}
 */
function marketplacePushWorld(array $connectionOverrides = [], array $productOverrides = []): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $connection = MarketplaceConnection::factory()->forBranch($branch)->create(array_merge([
        'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
        'name' => 'Toko ' . uniqid(),
    ], $connectionOverrides));
    $product = Product::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'selling_price' => 150000,
    ], $productOverrides));
    $mapping = MarketplaceProductMapping::factory()->forConnection($connection)->create([
        'product_id' => $product->id,
        'external_product_id' => 'MP-0001',
        'external_sku' => 'SKU-0001',
    ]);

    return [$company, $branch, $connection, $product, $mapping];
}

function marketplacePushBindAdapter(string $provider, FakeMarketplaceAdapter $adapter): void
{
    $manager = app(MarketplaceAdapterManager::class);
    $manager->extend($provider, fn (Container $container): MarketplaceAdapter => $adapter);
    app()->instance(MarketplaceAdapterManager::class, $manager);
}

describe('MarketplaceStockSyncService', function () {
    it('mendorong stok dari movement terbaru dan mencatat log outbound sukses', function () {
        [, $branch, $connection, $product] = marketplacePushWorld();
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
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(MarketplaceStockSyncService::class)->sync($connection);
        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($result['total'])->toBe(1)
            ->and($result['success'])->toBe(1)
            ->and($result['failed'])->toBe(0)
            ->and($adapter->stockPushes)->toHaveCount(1)
            ->and($adapter->stockPushes[0]['stock'])->toBe(40)
            ->and($log->direction)->toBe(MarketplaceSyncLog::DIRECTION_OUTBOUND)
            ->and($log->entity_type)->toBe('stock')
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_SUCCESS)
            ->and($log->payload['stock'])->toBe(40)
            ->and($connection->fresh()->last_synced_at)->not->toBeNull();
    });

    it('mencatat kegagalan per item tanpa menghentikan item lain', function () {
        [, , $connection, $product] = marketplacePushWorld();
        $second = MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-FALSE',
            'external_sku' => 'SKU-FALSE',
        ]);
        $third = MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-THROW',
            'external_sku' => 'SKU-THROW',
        ]);

        $adapter = new FakeMarketplaceAdapter;
        $adapter->stockResults['MP-FALSE'] = false;
        $adapter->stockResults['MP-THROW'] = new RuntimeException('Provider timeout');
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(MarketplaceStockSyncService::class)->sync($connection);
        $failed = MarketplaceSyncLog::query()->where('status', MarketplaceSyncLog::STATUS_FAILED)->get();
        $success = MarketplaceSyncLog::query()->where('status', MarketplaceSyncLog::STATUS_SUCCESS)->get();

        expect($result['total'])->toBe(3)
            ->and($result['success'])->toBe(1)
            ->and($result['failed'])->toBe(2)
            ->and($adapter->stockPushes)->toHaveCount(3)
            ->and($success)->toHaveCount(1)
            ->and($failed)->toHaveCount(2)
            ->and($failed->pluck('message')->all())->toContain('Marketplace rejected stock update.', 'Provider timeout')
            ->and($failed->pluck('entity_id')->all())->toContain($second->id, $third->id);
    });

    it('membatasi ukuran batch sesuai config dan argumen limit', function () {
        [, , $connection, $product] = marketplacePushWorld();
        MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-0002',
            'external_sku' => 'SKU-0002',
        ]);
        MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-0003',
            'external_sku' => 'SKU-0003',
        ]);

        config(['marketplace.sync_batch_size' => 2]);
        $adapter = new FakeMarketplaceAdapter;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $service = app(MarketplaceStockSyncService::class);
        $batch = $service->sync($connection);

        expect($batch['total'])->toBe(2)
            ->and($adapter->stockPushes)->toHaveCount(2);

        $single = $service->sync($connection, 1);

        expect($single['total'])->toBe(1)
            ->and($adapter->stockPushes)->toHaveCount(3);
    });

    it('hanya memproses pemetaan milik koneksi sendiri', function () {
        [, , $connectionA] = marketplacePushWorld();
        [, , $connectionB] = marketplacePushWorld();
        $adapter = new FakeMarketplaceAdapter;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(MarketplaceStockSyncService::class)->sync($connectionB);

        expect($result['total'])->toBe(1)
            ->and($adapter->stockPushes)->toHaveCount(1)
            ->and($adapter->stockPushes[0]['connection']->id)->toBe($connectionB->id)
            ->and($adapter->stockPushes[0]['mapping']->marketplace_connection_id)->toBe($connectionB->id)
            ->and(MarketplaceProductMapping::query()->where('marketplace_connection_id', $connectionA->id)->count())->toBe(1);
    });

    it('menolak koneksi nonaktif dan provider tanpa adapter tanpa menulis log', function () {
        [, , $inactive] = marketplacePushWorld();
        $inactive->update(['is_active' => false]);
        [, , $unsupported] = marketplacePushWorld([
            'provider' => MarketplaceConnection::PROVIDER_OTHER,
            'name' => 'Toko Lain ' . uniqid(),
        ]);
        $adapter = new FakeMarketplaceAdapter;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        expect(fn () => app(MarketplaceStockSyncService::class)->sync($inactive))
            ->toThrow(MarketplaceSyncException::class, 'is inactive')
            ->and(fn () => app(MarketplaceStockSyncService::class)->sync($unsupported))
            ->toThrow(MarketplaceSyncException::class, 'Unsupported marketplace adapter [other].');

        expect($adapter->stockPushes)->toBe([])
            ->and(MarketplaceSyncLog::query()->count())->toBe(0);
    });

    it('menjalankan aksi PushMarketplaceStockAction', function () {
        [, , $connection] = marketplacePushWorld();
        $adapter = new FakeMarketplaceAdapter;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(PushMarketplaceStockAction::class)->execute($connection);

        expect($result['success'])->toBe(1)
            ->and($adapter->stockPushes)->toHaveCount(1);
    });

    it('mendorong stok koneksi tanpa cabang dari seluruh gudang perusahaan', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $connection = MarketplaceConnection::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Tanpa Cabang ' . uniqid(),
        ]);
        $product = Product::factory()->create([
            'branch_id' => $branch->id,
            'selling_price' => 100000,
        ]);
        MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-COMPANY-001',
            'external_sku' => 'SKU-COMPANY-001',
        ]);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $otherWarehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);

        StockMovement::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'balance_after' => 7,
            'moved_at' => Carbon::now(),
        ]);
        StockMovement::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $otherWarehouse->id,
            'balance_after' => 99,
            'moved_at' => Carbon::now(),
        ]);

        $adapter = new FakeMarketplaceAdapter;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(MarketplaceStockSyncService::class)->push($connection);

        expect($result['total'])->toBe(1)
            ->and($result['success'])->toBe(1)
            ->and($adapter->stockPushes)->toHaveCount(1)
            ->and($adapter->stockPushes[0]['stock'])->toBe(7);
    });

    it('memakai pesan kegagalan bawaan saat exception tanpa pesan', function () {
        [, , $connection, $product] = marketplacePushWorld();
        $mapping = MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-EMPTY-ERR',
            'external_sku' => 'SKU-EMPTY-ERR',
        ]);
        $adapter = new FakeMarketplaceAdapter;
        $adapter->stockResults['MP-EMPTY-ERR'] = new RuntimeException('');
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(MarketplaceStockSyncService::class)->sync($connection);
        $failed = MarketplaceSyncLog::query()
            ->where('status', MarketplaceSyncLog::STATUS_FAILED)
            ->where('entity_id', $mapping->id)
            ->firstOrFail();

        expect($result['failed'])->toBe(1)
            ->and($failed->message)->toBe('Marketplace rejected stock update.');
    });

    it('menyiapkan konteks stok kosong saat tidak ada pemetaan', function () {
        [, , $connection] = marketplacePushWorld();
        $service = new class(app(MarketplaceSyncLogger::class), app(MarketplaceAdapterManager::class)) extends MarketplaceStockSyncService
        {
            /**
             * @param  list<MarketplaceProductMapping>  $mappings
             * @return array<int, mixed>
             */
            public function prepareContextForTest(MarketplaceConnection $connection, array $mappings): array
            {
                return $this->prepareContext($connection, $mappings);
            }
        };

        expect($service->prepareContextForTest($connection, []))->toBe([]);
    });
});

describe('MarketplacePriceSyncService', function () {
    it('mendorong harga selling_price produk dan mencatat log outbound sukses', function () {
        [, , $connection, $product] = marketplacePushWorld([], ['selling_price' => '125000.50']);
        $adapter = new FakeMarketplaceAdapter;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(MarketplacePriceSyncService::class)->sync($connection);
        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($result['total'])->toBe(1)
            ->and($result['success'])->toBe(1)
            ->and($result['failed'])->toBe(0)
            ->and($adapter->pricePushes)->toHaveCount(1)
            ->and($adapter->pricePushes[0]['price'])->toBe(125000.5)
            ->and($log->direction)->toBe(MarketplaceSyncLog::DIRECTION_OUTBOUND)
            ->and($log->entity_type)->toBe('price')
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_SUCCESS)
            ->and($log->payload['price'])->toBe(125000.5)
            ->and($product->id)->toBe($adapter->pricePushes[0]['mapping']->product_id)
            ->and($connection->fresh()->last_synced_at)->not->toBeNull();
    });

    it('mencatat kegagalan harga per item dan melanjutkan batch', function () {
        [, , $connection, $product] = marketplacePushWorld();
        $second = MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-PRICE-FAIL',
            'external_sku' => 'SKU-PRICE-FAIL',
        ]);
        $adapter = new FakeMarketplaceAdapter;
        $adapter->priceResults['MP-PRICE-FAIL'] = false;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(MarketplacePriceSyncService::class)->sync($connection);
        $failed = MarketplaceSyncLog::query()->where('status', MarketplaceSyncLog::STATUS_FAILED)->firstOrFail();

        expect($result['total'])->toBe(2)
            ->and($result['success'])->toBe(1)
            ->and($result['failed'])->toBe(1)
            ->and($failed->entity_type)->toBe('price')
            ->and($failed->entity_id)->toBe($second->id)
            ->and($failed->message)->toBe('Marketplace rejected price update.');
    });

    it('menolak koneksi nonaktif dan provider tanpa adapter tanpa menulis log', function () {
        [, , $inactive] = marketplacePushWorld();
        $inactive->update(['is_active' => false]);
        [, , $unsupported] = marketplacePushWorld([
            'provider' => MarketplaceConnection::PROVIDER_OTHER,
            'name' => 'Toko Lain ' . uniqid(),
        ]);
        $adapter = new FakeMarketplaceAdapter;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        expect(fn () => app(MarketplacePriceSyncService::class)->sync($inactive))
            ->toThrow(MarketplaceSyncException::class, 'is inactive')
            ->and(fn () => app(MarketplacePriceSyncService::class)->sync($unsupported))
            ->toThrow(MarketplaceSyncException::class, 'Unsupported marketplace adapter [other].');

        expect($adapter->pricePushes)->toBe([])
            ->and(MarketplaceSyncLog::query()->count())->toBe(0);
    });

    it('menjalankan aksi PushMarketplacePriceAction', function () {
        [, , $connection] = marketplacePushWorld();
        $adapter = new FakeMarketplaceAdapter;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(PushMarketplacePriceAction::class)->execute($connection);

        expect($result['success'])->toBe(1)
            ->and($adapter->pricePushes)->toHaveCount(1);
    });

    it('mengembalikan hasil kosong saat tidak ada pemetaan aktif', function () {
        [, , $connection, , $mapping] = marketplacePushWorld();
        $mapping->update(['is_active' => false]);
        $adapter = new FakeMarketplaceAdapter;
        marketplacePushBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(MarketplacePriceSyncService::class)->push($connection);

        expect($result)->toBe(['total' => 0, 'success' => 0, 'failed' => 0, 'results' => []])
            ->and($adapter->pricePushes)->toBe([])
            ->and(MarketplaceSyncLog::query()->count())->toBe(0)
            ->and($connection->fresh()->last_synced_at)->toBeNull();
    });
});

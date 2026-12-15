<?php

use App\Actions\Marketplace\PullMarketplaceOrdersAction;
use App\Exceptions\Marketplace\MarketplaceSyncException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceOrderMapping;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeMarketplaceAdapter;

uses(RefreshDatabase::class)->group('marketplace');

/**
 * @param  array<string, mixed>  $connectionOverrides
 * @return array{0: Company, 1: Branch, 2: MarketplaceConnection, 3: Product, 4: MarketplaceProductMapping}
 */
function marketplacePullWorld(array $connectionOverrides = []): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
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

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function marketplacePullOrder(array $overrides = []): array
{
    return array_merge([
        'external_order_id' => 'PULL-2027-0001',
        'external_status' => 'paid',
        'ordered_at' => '2027-03-05',
        'customer' => [
            'external_customer_id' => 'CUST-PULL-001',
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

function marketplacePullBindAdapter(string $provider, FakeMarketplaceAdapter $adapter): void
{
    $manager = app(MarketplaceAdapterManager::class);
    $manager->extend($provider, fn (Container $container): MarketplaceAdapter => $adapter);
    app()->instance(MarketplaceAdapterManager::class, $manager);
}

describe('PullMarketplaceOrdersAction', function () {
    it('menarik pesanan lewat adapter lalu meng-ingest semuanya', function () {
        [$company, $branch, $connection] = marketplacePullWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->fetchedOrders = [
            marketplacePullOrder(['external_order_id' => 'PULL-2027-0001']),
            marketplacePullOrder([
                'external_order_id' => 'PULL-2027-0002',
                'customer' => [
                    'external_customer_id' => 'CUST-PULL-002',
                    'name' => 'Andi Wijaya',
                    'email' => 'andi.wijaya@example.com',
                ],
            ]),
        ];
        marketplacePullBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $result = app(PullMarketplaceOrdersAction::class)->execute($connection, ['status' => 'paid']);

        expect($result['fetched'])->toBe(2)
            ->and($result['imported'])->toBe(2)
            ->and($result['mappings'])->toHaveCount(2)
            ->and($adapter->fetchOrdersOptions)->toBe(['status' => 'paid'])
            ->and(MarketplaceOrderMapping::query()->count())->toBe(2)
            ->and(SalesOrder::query()->count())->toBe(2)
            ->and(Customer::query()->count())->toBe(2)
            ->and(SalesOrder::query()->where('company_id', $company->id)->where('branch_id', $branch->id)->count())->toBe(2)
            ->and(MarketplaceSyncLog::query()
                ->where('direction', MarketplaceSyncLog::DIRECTION_INBOUND)
                ->where('entity_type', 'order')
                ->where('status', MarketplaceSyncLog::STATUS_SUCCESS)
                ->count())->toBe(2)
            ->and($connection->fresh()->last_synced_at)->not->toBeNull();
    });

    it('idempoten saat penarikan mengembalikan pesanan yang sama', function () {
        [, , $connection] = marketplacePullWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->fetchedOrders = [marketplacePullOrder()];
        marketplacePullBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $action = app(PullMarketplaceOrdersAction::class);
        $first = $action->execute($connection);
        $second = $action->execute($connection);

        $latestLog = MarketplaceSyncLog::query()->orderByDesc('id')->firstOrFail();

        expect($first['imported'])->toBe(1)
            ->and($second['imported'])->toBe(1)
            ->and(SalesOrder::query()->count())->toBe(1)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(1)
            ->and($latestLog->payload['duplicate'])->toBeTrue();
    });

    it('mencatat kegagalan fetch tanpa membuat sales order atau pemetaan', function () {
        [, , $connection] = marketplacePullWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->fetchOrdersException = new RuntimeException('Marketplace API down');
        marketplacePullBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        expect(fn () => app(PullMarketplaceOrdersAction::class)->execute($connection))
            ->toThrow(MarketplaceSyncException::class, 'Failed to fetch marketplace orders');

        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($log->direction)->toBe(MarketplaceSyncLog::DIRECTION_INBOUND)
            ->and($log->entity_type)->toBe('order')
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($log->message)->toContain('Marketplace API down')
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(Customer::query()->count())->toBe(0);
    });

    it('menolak koneksi nonaktif dan provider tanpa adapter tanpa menulis log', function () {
        [, , $inactive] = marketplacePullWorld();
        $inactive->update(['is_active' => false]);
        [, , $unsupported] = marketplacePullWorld([
            'provider' => MarketplaceConnection::PROVIDER_OTHER,
            'name' => 'Toko Lain ' . uniqid(),
        ]);
        $adapter = new FakeMarketplaceAdapter;
        $adapter->fetchedOrders = [marketplacePullOrder()];
        marketplacePullBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        expect(fn () => app(PullMarketplaceOrdersAction::class)->execute($inactive))
            ->toThrow(MarketplaceSyncException::class, 'is inactive');

        expect(fn () => app(PullMarketplaceOrdersAction::class)->execute($unsupported))
            ->toThrow(MarketplaceSyncException::class, 'Unsupported marketplace adapter [other].');

        expect(MarketplaceSyncLog::query()->count())->toBe(0)
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0);
    });
});

<?php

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
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeMarketplaceAdapter;

uses(RefreshDatabase::class)->group('marketplace');

/**
 * @param  array<string, mixed>  $connectionOverrides
 * @param  array<string, mixed>  $productOverrides
 * @return array{0: Company, 1: Branch, 2: MarketplaceConnection, 3: Product, 4: MarketplaceProductMapping}
 */
function marketplaceWebhookWorld(array $connectionOverrides = [], array $productOverrides = []): array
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

function marketplaceWebhookBindAdapter(string $provider, FakeMarketplaceAdapter $adapter): void
{
    $manager = app(MarketplaceAdapterManager::class);
    $manager->extend($provider, fn (Container $container): MarketplaceAdapter => $adapter);
    app()->instance(MarketplaceAdapterManager::class, $manager);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function marketplaceWebhookOrder(array $overrides = []): array
{
    return array_merge([
        'external_order_id' => 'SHP-2027-0001',
        'external_status' => 'paid',
        'ordered_at' => '2027-03-05T10:00:00+07:00',
        'customer' => [
            'external_customer_id' => 'CUST-001',
            'name' => 'Budi Santoso',
            'email' => 'budi.santoso@example.com',
            'phone' => '081234567890',
            'address' => 'Jl. Merdeka No. 1',
        ],
        'items' => [[
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
            'description' => 'Produk Contoh',
            'quantity' => 2,
            'unit_price' => 150000,
        ]],
    ], $overrides);
}

function marketplaceWebhookSign(string $body, string $secret): string
{
    return hash_hmac('sha256', $body, $secret);
}

function marketplaceWebhookPostRaw(string $uri, array $payload, ?string $signature = null): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ];

    if ($signature !== null) {
        $server['HTTP_X_MARKETPLACE_SIGNATURE'] = $signature;
    }

    return test()->call('POST', $uri, [], [], [], $server, $body);
}

function marketplaceWebhookPostRawBody(string $uri, string $body): TestResponse
{
    return test()->call('POST', $uri, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $body);
}

function marketplaceWebhookHmacVerifier(): Closure
{
    return static function (Request $request, MarketplaceConnection $connection): bool {
        $signature = (string) $request->header('X-Marketplace-Signature', '');
        $expected = hash_hmac('sha256', $request->getContent(), (string) $connection->webhook_secret);

        return $signature !== '' && hash_equals($expected, $signature);
    };
}

describe('webhook marketplace', function () {
    it('memverifikasi tanda tangan valid, meng-ingest pesanan, dan mencatat log sinkronisasi', function () {
        [$company, $branch, $connection, $product] = marketplaceWebhookWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = marketplaceWebhookHmacVerifier();
        $adapter->orders = [marketplaceWebhookOrder()];
        marketplaceWebhookBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $payload = marketplaceWebhookOrder();
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = marketplaceWebhookSign($body, (string) $connection->webhook_secret);

        marketplaceWebhookPostRaw("/api/webhooks/marketplace/{$connection->ulid}", $payload, $signature)
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('processed', 1);

        $mapping = MarketplaceOrderMapping::query()->firstOrFail();
        $order = SalesOrder::query()->with('items')->firstOrFail();
        $customer = Customer::query()->firstOrFail();
        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($adapter->verifyCalls)->toBe(1)
            ->and($mapping->marketplace_connection_id)->toBe($connection->id)
            ->and($mapping->sales_order_id)->toBe($order->id)
            ->and($mapping->external_order_id)->toBe('SHP-2027-0001')
            ->and($mapping->external_status)->toBe('paid')
            ->and($mapping->synced_at)->not->toBeNull()
            ->and($order->company_id)->toBe($company->id)
            ->and($order->branch_id)->toBe($branch->id)
            ->and($order->customer_id)->toBe($customer->id)
            ->and($order->notes)->toContain('SHP-2027-0001')
            ->and($order->items)->toHaveCount(1)
            ->and($order->items->first()->product_id)->toBe($product->id)
            ->and($order->items->first()->quantity)->toBe('2.00')
            ->and($order->items->first()->unit_price)->toBe('150000.00')
            ->and($order->grand_total)->toBe('300000.00')
            ->and($log->direction)->toBe(MarketplaceSyncLog::DIRECTION_INBOUND)
            ->and($log->entity_type)->toBe('order')
            ->and($log->entity_id)->toBe($mapping->id)
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_SUCCESS)
            ->and($log->payload['sales_order_id'])->toBe($order->id)
            ->and($connection->fresh()->last_synced_at)->not->toBeNull();
    });

    it('menolak tanda tangan tidak valid dengan 401 tanpa efek samping', function () {
        [, , $connection] = marketplaceWebhookWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = marketplaceWebhookHmacVerifier();
        $adapter->orders = [marketplaceWebhookOrder()];
        marketplaceWebhookBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        marketplaceWebhookPostRaw(
            "/api/webhooks/marketplace/{$connection->ulid}",
            marketplaceWebhookOrder(),
            str_repeat('0', 64),
        )->assertUnauthorized();

        expect($adapter->verifyCalls)->toBe(1)
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(MarketplaceSyncLog::query()->count())->toBe(0)
            ->and(Customer::query()->count())->toBe(0);
    });

    it('mengembalikan 404 untuk koneksi nonaktif, tidak dikenal, atau provider tanpa adapter', function () {
        [, , $inactive] = marketplaceWebhookWorld(['is_active' => false]);
        [, , $unsupported] = marketplaceWebhookWorld([
            'provider' => MarketplaceConnection::PROVIDER_OTHER,
            'name' => 'Toko Lain ' . uniqid(),
        ]);

        marketplaceWebhookPostRaw(
            "/api/webhooks/marketplace/{$inactive->ulid}",
            marketplaceWebhookOrder(),
            'signature',
        )->assertNotFound();

        marketplaceWebhookPostRaw(
            '/api/webhooks/marketplace/01ARZ3NDEKTSV4RRFFQ69G5FAV',
            marketplaceWebhookOrder(),
            'signature',
        )->assertNotFound();

        marketplaceWebhookPostRaw(
            "/api/webhooks/marketplace/{$unsupported->ulid}",
            marketplaceWebhookOrder(),
            'signature',
        )->assertNotFound();

        expect(SalesOrder::query()->count())->toBe(0)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(MarketplaceSyncLog::query()->count())->toBe(0);
    });

    it('idempoten saat webhook pesanan yang sama dikirim ulang', function () {
        [, , $connection] = marketplaceWebhookWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = marketplaceWebhookHmacVerifier();
        $adapter->orders = [marketplaceWebhookOrder()];
        marketplaceWebhookBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $payload = marketplaceWebhookOrder();
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = marketplaceWebhookSign($body, (string) $connection->webhook_secret);
        $uri = "/api/webhooks/marketplace/{$connection->ulid}";

        marketplaceWebhookPostRaw($uri, $payload, $signature)
            ->assertOk()
            ->assertJsonPath('processed', 1);

        $adapter->orders = [marketplaceWebhookOrder(['external_status' => 'shipped'])];
        $updatedPayload = marketplaceWebhookOrder(['external_status' => 'shipped']);
        $updatedBody = json_encode($updatedPayload, JSON_THROW_ON_ERROR);
        $updatedSignature = marketplaceWebhookSign($updatedBody, (string) $connection->webhook_secret);

        marketplaceWebhookPostRaw($uri, $updatedPayload, $updatedSignature)
            ->assertOk()
            ->assertJsonPath('processed', 1);

        $mapping = MarketplaceOrderMapping::query()->firstOrFail();
        $latestLog = MarketplaceSyncLog::query()->orderByDesc('id')->firstOrFail();

        expect(SalesOrder::query()->count())->toBe(1)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(1)
            ->and(Customer::query()->count())->toBe(1)
            ->and($mapping->external_status)->toBe('shipped')
            ->and($mapping->sales_order_id)->not->toBeNull()
            ->and(MarketplaceSyncLog::query()->where('status', MarketplaceSyncLog::STATUS_SUCCESS)->count())->toBe(2)
            ->and($latestLog->payload['duplicate'])->toBeTrue();
    });

    it('melewati item tanpa pemetaan produk dan menandainya di metadata serta log tanpa gagal', function () {
        [, , $connection] = marketplaceWebhookWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = marketplaceWebhookHmacVerifier();
        $adapter->orders = [
            marketplaceWebhookOrder([
                'external_order_id' => 'SHP-2027-0010',
                'items' => [
                    [
                        'external_product_id' => 'MP-0001',
                        'external_sku' => 'SKU-0001',
                        'quantity' => 1,
                        'unit_price' => 150000,
                    ],
                    [
                        'external_product_id' => 'MP-UNKNOWN',
                        'external_sku' => 'SKU-UNKNOWN',
                        'description' => 'Produk Tidak Terpetakan',
                        'quantity' => 3,
                        'unit_price' => 50000,
                    ],
                ],
            ]),
            marketplaceWebhookOrder([
                'external_order_id' => 'SHP-2027-0011',
                'items' => [[
                    'external_product_id' => 'MP-UNKNOWN-2',
                    'external_sku' => 'SKU-UNKNOWN-2',
                    'quantity' => 1,
                    'unit_price' => 50000,
                ]],
            ]),
        ];
        marketplaceWebhookBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $payload = marketplaceWebhookOrder();
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = marketplaceWebhookSign($body, (string) $connection->webhook_secret);

        marketplaceWebhookPostRaw("/api/webhooks/marketplace/{$connection->ulid}", $payload, $signature)
            ->assertOk()
            ->assertJsonPath('processed', 2);

        $first = MarketplaceOrderMapping::query()->where('external_order_id', 'SHP-2027-0010')->firstOrFail();
        $second = MarketplaceOrderMapping::query()->where('external_order_id', 'SHP-2027-0011')->firstOrFail();
        $order = SalesOrder::query()->with('items')->firstOrFail();

        expect($order->items)->toHaveCount(1)
            ->and($first->sales_order_id)->toBe($order->id)
            ->and($first->metadata['unmapped_items'])->toHaveCount(1)
            ->and($first->metadata['unmapped_items'][0]['external_product_id'])->toBe('MP-UNKNOWN')
            ->and($second->sales_order_id)->toBeNull()
            ->and($second->metadata['unmapped_items'])->toHaveCount(1)
            ->and($second->metadata['unmapped_items'][0]['external_product_id'])->toBe('MP-UNKNOWN-2')
            ->and(SalesOrder::query()->count())->toBe(1);

        $successLog = MarketplaceSyncLog::query()
            ->where('status', MarketplaceSyncLog::STATUS_SUCCESS)
            ->where('entity_id', $first->id)
            ->firstOrFail();
        $failedLog = MarketplaceSyncLog::query()
            ->where('status', MarketplaceSyncLog::STATUS_FAILED)
            ->where('entity_id', $second->id)
            ->firstOrFail();

        expect($successLog->payload['unmapped_items'])->toHaveCount(1)
            ->and($successLog->message)->toContain('unmapped')
            ->and($failedLog->message)->toContain('No mapped products');
    });

    it('mengisolasi pemetaan dan sales order lintas perusahaan berdasarkan koneksi', function () {
        [$companyA, $branchA, $connectionA, $productA] = marketplaceWebhookWorld();
        [$companyB, $branchB, $connectionB, $productB] = marketplaceWebhookWorld();

        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = marketplaceWebhookHmacVerifier();
        $adapter->orders = [marketplaceWebhookOrder(['external_order_id' => 'ORD-SHARED'])];
        marketplaceWebhookBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $payload = marketplaceWebhookOrder(['external_order_id' => 'ORD-SHARED']);
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        marketplaceWebhookPostRaw(
            "/api/webhooks/marketplace/{$connectionA->ulid}",
            $payload,
            marketplaceWebhookSign($body, (string) $connectionA->webhook_secret),
        )->assertOk();

        marketplaceWebhookPostRaw(
            "/api/webhooks/marketplace/{$connectionB->ulid}",
            $payload,
            marketplaceWebhookSign($body, (string) $connectionB->webhook_secret),
        )->assertOk();

        $orderA = SalesOrder::query()->where('company_id', $companyA->id)->with('items')->firstOrFail();
        $orderB = SalesOrder::query()->where('company_id', $companyB->id)->with('items')->firstOrFail();
        $mappingA = MarketplaceOrderMapping::query()->where('marketplace_connection_id', $connectionA->id)->firstOrFail();
        $mappingB = MarketplaceOrderMapping::query()->where('marketplace_connection_id', $connectionB->id)->firstOrFail();

        expect(SalesOrder::query()->count())->toBe(2)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(2)
            ->and($orderA->branch_id)->toBe($branchA->id)
            ->and($orderB->branch_id)->toBe($branchB->id)
            ->and($orderA->items->first()->product_id)->toBe($productA->id)
            ->and($orderB->items->first()->product_id)->toBe($productB->id)
            ->and($mappingA->sales_order_id)->toBe($orderA->id)
            ->and($mappingB->sales_order_id)->toBe($orderB->id);
    });

    it('mengembalikan 401 saat verifikasi adapter melempar exception', function () {
        [, , $connection] = marketplaceWebhookWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = static function (Request $request, MarketplaceConnection $connection): bool {
            throw new RuntimeException('Verifier broken');
        };
        $adapter->orders = [marketplaceWebhookOrder()];
        marketplaceWebhookBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        marketplaceWebhookPostRaw(
            "/api/webhooks/marketplace/{$connection->ulid}",
            marketplaceWebhookOrder(),
            'signature',
        )->assertUnauthorized()->assertJsonPath('message', 'Unauthorized.');

        expect($adapter->verifyCalls)->toBe(1)
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(MarketplaceSyncLog::query()->count())->toBe(0);
    });

    it('mengembalikan 500 saat pemrosesan pesanan webhook gagal', function () {
        [, , $connection] = marketplaceWebhookWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = static fn (Request $request, MarketplaceConnection $connection): bool => true;
        $adapter->parseOrderWebhookException = new RuntimeException('Adapter parse failure');
        marketplaceWebhookBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        marketplaceWebhookPostRaw(
            "/api/webhooks/marketplace/{$connection->ulid}",
            marketplaceWebhookOrder(),
            'signature',
        )->assertStatus(500)->assertJsonPath('message', 'Webhook processing failed.');

        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($log->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($log->message)->toContain('Adapter parse failure')
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0);
    });

    it('menolak webhook koneksi tanpa webhook_secret secara fail-closed', function () {
        [, , $connection] = marketplaceWebhookWorld(['webhook_secret' => null]);
        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = static fn (Request $request, MarketplaceConnection $connection): bool => true;
        $adapter->orders = [marketplaceWebhookOrder()];
        marketplaceWebhookBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        marketplaceWebhookPostRaw(
            "/api/webhooks/marketplace/{$connection->ulid}",
            marketplaceWebhookOrder(),
            'signature',
        )->assertUnauthorized()->assertJsonPath('message', 'Unauthorized.');

        expect($adapter->verifyCalls)->toBe(0)
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(MarketplaceSyncLog::query()->count())->toBe(0);
    });

    it('memperlakukan body JSON rusak atau skalar sebagai payload kosong', function () {
        [, , $connection] = marketplaceWebhookWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = static fn (Request $request, MarketplaceConnection $connection): bool => true;
        marketplaceWebhookBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        marketplaceWebhookPostRawBody("/api/webhooks/marketplace/{$connection->ulid}", '{not-json')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('processed', 0);

        marketplaceWebhookPostRawBody("/api/webhooks/marketplace/{$connection->ulid}", '123')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('processed', 0);

        expect($adapter->verifyCalls)->toBe(2)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(MarketplaceSyncLog::query()->count())->toBe(0);
    });
});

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
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeMarketplaceAdapter;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('marketplace');

/**
 * @return array{companyA: Company, companyB: Company, branchA1: Branch, branchA2: Branch, branchB1: Branch}
 */
function marketplaceSecurityWorld(): array
{
    $companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create([
            'name' => 'PT Sinar Nusantara',
            'is_default' => true,
        ]);
    $companyA->update(['name' => 'PT Sinar Nusantara']);

    $companyB = Company::factory()->create([
        'name' => 'PT Bumi Lestari',
        'is_default' => false,
    ]);
    $branchA1 = Branch::factory()->create([
        'company_id' => $companyA->id,
        'name' => 'Kantor Jakarta',
    ]);
    $branchA2 = Branch::factory()->create([
        'company_id' => $companyA->id,
        'name' => 'Cabang Bandung',
    ]);
    $branchB1 = Branch::factory()->create([
        'company_id' => $companyB->id,
        'name' => 'Kantor Surabaya',
    ]);

    return [
        'companyA' => $companyA,
        'companyB' => $companyB,
        'branchA1' => $branchA1,
        'branchA2' => $branchA2,
        'branchB1' => $branchB1,
    ];
}

/**
 * @param  array<int, string>  $basePermissions
 * @param  array<int, string>  $extraPermissions
 */
function marketplaceSecurityUser(
    Branch $branch,
    array $basePermissions = ['marketplace_connection'],
    array $extraPermissions = [],
): User {
    return CreatesBranchScopedUser::make($branch->id, $basePermissions, $extraPermissions);
}

/**
 * @param  array<int, string>  $extraPermissions
 */
function marketplaceSecurityFullUser(Branch $branch, array $extraPermissions = []): User
{
    return marketplaceSecurityUser($branch, ['marketplace_connection'], [
        'marketplace_connection.create',
        'marketplace_connection.edit',
        'marketplace_connection.delete',
        'marketplace_connection.sync',
        ...$extraPermissions,
    ]);
}

/**
 * @param  array<int, string>  $extraPermissions
 */
function marketplaceSecurityCompanyWideUser(array $extraPermissions = []): User
{
    // Perusahaan default world adalah companyA; view_all_branches tetap dibatasi perusahaan aktif.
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

/**
 * @param  array<string, mixed>  $overrides
 */
function marketplaceSecurityConnection(Branch $branch, array $overrides = []): MarketplaceConnection
{
    return MarketplaceConnection::factory()->forBranch($branch)->create(array_merge([
        'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
        'name' => 'Toko ' . uniqid(),
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function marketplaceSecurityProduct(Branch $branch, array $overrides = []): Product
{
    return Product::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'selling_price' => 150000,
        'status' => 'active',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function marketplaceSecurityMapping(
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

function marketplaceSecurityBindAdapter(string $provider, FakeMarketplaceAdapter $adapter): void
{
    $manager = app(MarketplaceAdapterManager::class);
    $manager->extend($provider, fn (Container $container): MarketplaceAdapter => $adapter);
    app()->instance(MarketplaceAdapterManager::class, $manager);
}

function marketplaceSecuritySign(string $body, string $secret): string
{
    return hash_hmac('sha256', $body, $secret);
}

/**
 * @param  array<string, mixed>  $payload
 */
function marketplaceSecurityPostRaw(string $uri, array $payload, ?string $signature = null): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);

    return marketplaceSecurityPostRawBody($uri, $body, $signature);
}

function marketplaceSecurityPostRawBody(string $uri, string $body, ?string $signature = null): TestResponse
{
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ];

    if ($signature !== null) {
        $server['HTTP_X_MARKETPLACE_SIGNATURE'] = $signature;
    }

    return test()->call('POST', $uri, [], [], [], $server, $body);
}

function marketplaceSecurityHmacVerifier(): Closure
{
    return static function (Request $request, MarketplaceConnection $connection): bool {
        $signature = (string) $request->header('X-Marketplace-Signature', '');
        $expected = hash_hmac('sha256', $request->getContent(), (string) $connection->webhook_secret);

        return $signature !== '' && hash_equals($expected, $signature);
    };
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function marketplaceSecurityOrder(array $overrides = []): array
{
    return array_merge([
        'external_order_id' => 'SHP-2026-9001',
        'external_status' => 'paid',
        'ordered_at' => '2026-12-05T10:00:00+07:00',
        'customer' => [
            'external_customer_id' => 'CUST-9001',
            'name' => 'Budi Santoso',
            'email' => 'budi.santoso@example.com',
            'phone' => '081234567890',
            'address' => 'Jl. Merdeka No. 1',
        ],
        'items' => [[
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
            'description' => 'Pesanan marketplace',
            'quantity' => 1,
            'unit_price' => 150000,
        ]],
    ], $overrides);
}

describe('isolasi lintas perusahaan dan cabang Marketplace', function () {
    it('membatasi koneksi, pemetaan, log, dan pemicu sinkronisasi pada perusahaan serta cabang', function () {
        $world = marketplaceSecurityWorld();
        $ownConnection = marketplaceSecurityConnection($world['branchA1'], ['name' => 'Toko Cabang Jakarta']);
        $otherBranchConnection = marketplaceSecurityConnection($world['branchA2'], ['name' => 'Toko Cabang Bandung']);
        $foreignConnection = marketplaceSecurityConnection($world['branchB1'], ['name' => 'Toko Perusahaan Lain']);

        $ownProduct = marketplaceSecurityProduct($world['branchA1']);
        $otherBranchProduct = marketplaceSecurityProduct($world['branchA2']);
        $foreignProduct = marketplaceSecurityProduct($world['branchB1']);
        $ownMapping = marketplaceSecurityMapping($ownConnection, $ownProduct, [
            'external_product_id' => 'MP-OWN-001',
        ]);
        $otherBranchMapping = marketplaceSecurityMapping($otherBranchConnection, $otherBranchProduct, [
            'external_product_id' => 'MP-OTHER-BRANCH-001',
        ]);
        $foreignMapping = marketplaceSecurityMapping($foreignConnection, $foreignProduct, [
            'external_product_id' => 'MP-FOREIGN-001',
        ]);
        $ownLog = MarketplaceSyncLog::factory()->forConnection($ownConnection)->create([
            'message' => 'Log cabang sendiri',
        ]);
        MarketplaceSyncLog::factory()->forConnection($otherBranchConnection)->create([
            'message' => 'Log cabang lain',
        ]);
        MarketplaceSyncLog::factory()->forConnection($foreignConnection)->create([
            'message' => 'Log perusahaan lain',
        ]);

        $adapter = new FakeMarketplaceAdapter;
        marketplaceSecurityBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);
        Sanctum::actingAs(marketplaceSecurityFullUser($world['branchA1']));

        $list = getJson('/api/marketplace/connections')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownConnection->ulid);

        expect($list->getContent())
            ->not->toContain($otherBranchConnection->ulid)
            ->not->toContain($foreignConnection->ulid)
            ->not->toContain('Toko Cabang Bandung')
            ->not->toContain('Toko Perusahaan Lain');

        getJson("/api/marketplace/connections/{$ownConnection->ulid}")->assertOk();
        getJson("/api/marketplace/connections/{$otherBranchConnection->ulid}")->assertNotFound();
        getJson("/api/marketplace/connections/{$foreignConnection->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden')
            ->assertJsonMissingPath('data');

        putJson("/api/marketplace/connections/{$otherBranchConnection->ulid}", ['name' => 'Coba Ubah'])
            ->assertNotFound();
        putJson("/api/marketplace/connections/{$foreignConnection->ulid}", ['name' => 'Coba Ubah'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        patchJson("/api/marketplace/connections/{$otherBranchConnection->ulid}", ['is_active' => false])
            ->assertNotFound();
        deleteJson("/api/marketplace/connections/{$otherBranchConnection->ulid}")->assertNotFound();
        deleteJson("/api/marketplace/connections/{$foreignConnection->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/test-connection")
            ->assertNotFound();
        postJson("/api/marketplace/connections/{$foreignConnection->ulid}/test-connection")
            ->assertForbidden();

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Koneksi Cabang Lain',
            'branch_id' => $world['branchA2']->id,
        ])->assertNotFound();

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Koneksi Perusahaan Lain',
            'branch_id' => $world['branchB1']->id,
        ])->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        getJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownMapping->ulid);
        getJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/product-mappings")
            ->assertNotFound();
        getJson("/api/marketplace/connections/{$foreignConnection->ulid}/product-mappings")
            ->assertForbidden();

        postJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/product-mappings", [
            'product_id' => $ownProduct->id,
            'external_product_id' => 'MP-LINTAS-CABANG',
        ])->assertNotFound();
        postJson("/api/marketplace/connections/{$foreignConnection->ulid}/product-mappings", [
            'product_id' => $ownProduct->id,
            'external_product_id' => 'MP-LINTAS-PERUSAHAAN',
        ])->assertForbidden();

        putJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings/{$otherBranchMapping->ulid}", [
            'external_sku' => 'SKU-CROSS-CONNECTION',
        ])->assertNotFound();
        putJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings/{$foreignMapping->ulid}", [
            'external_sku' => 'SKU-CROSS-COMPANY',
        ])->assertNotFound();
        deleteJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings/{$otherBranchMapping->ulid}")
            ->assertNotFound();
        deleteJson("/api/marketplace/connections/{$foreignConnection->ulid}/product-mappings/{$foreignMapping->ulid}")
            ->assertForbidden();

        postJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings", [
            'product_id' => $foreignProduct->id,
            'external_product_id' => 'MP-PRODUK-ASING',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('product_id')
            ->assertJsonPath('errors.product_id.0', __('marketplace.product_company_mismatch'));

        $logs = getJson("/api/marketplace/connections/{$ownConnection->ulid}/sync-logs")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownLog->id);

        expect($logs->getContent())
            ->toContain('Log cabang sendiri')
            ->not->toContain('Log cabang lain')
            ->not->toContain('Log perusahaan lain')
            ->not->toContain($otherBranchConnection->ulid)
            ->not->toContain($foreignConnection->ulid);

        getJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/sync-logs")->assertNotFound();
        getJson("/api/marketplace/connections/{$foreignConnection->ulid}/sync-logs")
            ->assertForbidden();

        postJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/sync-stock")->assertNotFound();
        postJson("/api/marketplace/connections/{$foreignConnection->ulid}/sync-stock")->assertForbidden();
        postJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/sync-orders")->assertNotFound();
        postJson("/api/marketplace/connections/{$foreignConnection->ulid}/sync-orders")->assertForbidden();

        expect($adapter->stockPushes)->toBe([])
            ->and(MarketplaceProductMapping::query()->whereKey($otherBranchMapping->id)->value('external_sku'))
            ->not->toBe('SKU-CROSS-CONNECTION')
            ->and(MarketplaceProductMapping::query()->whereKey($foreignMapping->id)->exists())->toBeTrue();

        Sanctum::actingAs(marketplaceSecurityCompanyWideUser());

        $companyWideList = getJson('/api/marketplace/connections')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        expect($companyWideList->getContent())->not->toContain($foreignConnection->ulid);

        getJson("/api/marketplace/connections/{$otherBranchConnection->ulid}")->assertOk();
        getJson("/api/marketplace/connections/{$foreignConnection->ulid}")->assertForbidden();
        getJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/product-mappings")->assertOk();
        getJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/sync-logs")->assertOk();

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Pindah ke Perusahaan Lain',
            'branch_id' => $world['branchB1']->id,
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        putJson("/api/marketplace/connections/{$ownConnection->ulid}", [
            'branch_id' => $world['branchB1']->id,
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        putJson("/api/marketplace/connections/{$ownConnection->ulid}", [
            'branch_id' => $world['branchA2']->id,
        ])->assertOk()->assertJsonPath('data.branch_id', $world['branchA2']->id);

        Sanctum::actingAs(marketplaceSecurityFullUser($world['branchB1']));

        getJson('/api/marketplace/connections')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $foreignConnection->ulid);
        getJson("/api/marketplace/connections/{$ownConnection->ulid}")->assertForbidden();
    });

    it('menolak webhook lintas perusahaan dan tidak membocorkan pesanan ke koneksi lain', function () {
        $world = marketplaceSecurityWorld();
        $connectionA = marketplaceSecurityConnection($world['branchA1'], ['name' => 'Toko Perusahaan A']);
        $connectionB = marketplaceSecurityConnection($world['branchB1'], ['name' => 'Toko Perusahaan B']);
        $productA = marketplaceSecurityProduct($world['branchA1']);
        $productB = marketplaceSecurityProduct($world['branchB1']);
        marketplaceSecurityMapping($connectionA, $productA, [
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
        ]);
        marketplaceSecurityMapping($connectionB, $productB, [
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
        ]);

        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = marketplaceSecurityHmacVerifier();
        $adapter->orders = [marketplaceSecurityOrder(['external_order_id' => 'ORD-SHARED-001'])];
        marketplaceSecurityBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $payload = marketplaceSecurityOrder(['external_order_id' => 'ORD-SHARED-001']);
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $uriB = "/api/webhooks/marketplace/{$connectionB->ulid}";

        marketplaceSecurityPostRaw($uriB, $payload)->assertUnauthorized();
        marketplaceSecurityPostRaw($uriB, $payload, str_repeat('0', 64))->assertUnauthorized();
        marketplaceSecurityPostRaw($uriB, $payload, marketplaceSecuritySign($body, (string) $connectionA->webhook_secret))
            ->assertUnauthorized();
        marketplaceSecurityPostRawBody(
            $uriB,
            json_encode(marketplaceSecurityOrder([
                'external_order_id' => 'ORD-SHARED-001',
                'external_status' => 'shipped',
            ]), JSON_THROW_ON_ERROR),
            marketplaceSecuritySign($body, (string) $connectionB->webhook_secret),
        )->assertUnauthorized();

        expect($adapter->verifyCalls)->toBe(4)
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(Customer::query()->count())->toBe(0)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(MarketplaceSyncLog::query()->count())->toBe(0)
            ->and($connectionA->fresh()->last_synced_at)->toBeNull()
            ->and($connectionB->fresh()->last_synced_at)->toBeNull();

        marketplaceSecurityPostRaw(
            $uriB,
            $payload,
            marketplaceSecuritySign($body, (string) $connectionB->webhook_secret),
        )->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('processed', 1);

        $orderB = SalesOrder::query()->with('items')->firstOrFail();
        $mappingB = MarketplaceOrderMapping::query()->firstOrFail();
        $logB = MarketplaceSyncLog::query()->firstOrFail();

        expect(SalesOrder::query()->count())->toBe(1)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(1)
            ->and($orderB->company_id)->toBe($world['companyB']->id)
            ->and($orderB->branch_id)->toBe($world['branchB1']->id)
            ->and($orderB->items->first()->product_id)->toBe($productB->id)
            ->and($mappingB->marketplace_connection_id)->toBe($connectionB->id)
            ->and($logB->marketplace_connection_id)->toBe($connectionB->id)
            ->and($connectionA->fresh()->last_synced_at)->toBeNull()
            ->and($connectionB->fresh()->last_synced_at)->not->toBeNull();

        marketplaceSecurityPostRaw(
            "/api/webhooks/marketplace/{$connectionA->ulid}",
            $payload,
            marketplaceSecuritySign($body, (string) $connectionB->webhook_secret),
        )->assertUnauthorized();

        marketplaceSecurityPostRaw(
            "/api/webhooks/marketplace/{$connectionA->ulid}",
            $payload,
            marketplaceSecuritySign($body, (string) $connectionA->webhook_secret),
        )->assertOk()->assertJsonPath('processed', 1);

        $orderA = SalesOrder::query()
            ->where('company_id', $world['companyA']->id)
            ->with('items')
            ->firstOrFail();
        $orderBAfter = SalesOrder::query()
            ->where('company_id', $world['companyB']->id)
            ->with('items')
            ->firstOrFail();

        expect(SalesOrder::query()->count())->toBe(2)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(2)
            ->and($orderA->branch_id)->toBe($world['branchA1']->id)
            ->and($orderA->items->first()->product_id)->toBe($productA->id)
            ->and($orderBAfter->items->first()->product_id)->toBe($productB->id);
    });
});

describe('kredensial dan rahasia Marketplace', function () {
    it('tidak pernah mengembalikan kredensial, webhook secret, atau config sensitif lewat API', function () {
        $world = marketplaceSecurityWorld();
        $connection = marketplaceSecurityConnection($world['branchA1'], [
            'name' => 'Toko Rahasia',
            'credentials' => [
                'partner_id' => '100234567',
                'partner_key' => 'rahasia-partner-key-9f2c',
                'shop_id' => '778899',
            ],
            'webhook_secret' => 'rahasia-webhook-8b1d',
        ]);
        $product = marketplaceSecurityProduct($world['branchA1']);
        marketplaceSecurityMapping($connection, $product, [
            'external_product_id' => 'MP-RAHASIA-001',
            'external_sku' => 'SKU-RAHASIA-001',
        ]);

        Sanctum::actingAs(marketplaceSecurityFullUser($world['branchA1']));

        $created = postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Rahasia Baru',
            'branch_id' => $world['branchA1']->id,
            'credentials' => [
                'partner_id' => '200345678',
                'partner_key' => 'rahasia-baru-partner-key-7a1c',
                'shop_id' => '889900',
            ],
            'webhook_secret' => 'rahasia-baru-webhook-3d5e',
            'config' => [
                'sync_stock' => true,
                'sync_price' => false,
                'sync_orders' => true,
                'api_key' => 'rahasia-config-key',
                'client_secret' => 'rahasia-client-secret',
                'nested' => [
                    'token' => 'rahasia-nested-token',
                    'password' => 'rahasia-nested-password',
                    'visible' => 'nilai-terlihat',
                ],
            ],
        ]);

        $created->assertCreated()
            ->assertJsonPath('data.has_credentials', true)
            ->assertJsonPath('data.has_webhook_secret', true)
            ->assertJsonPath('data.config.sync_stock', true)
            ->assertJsonPath('data.config.sync_price', false)
            ->assertJsonPath('data.config.nested.visible', 'nilai-terlihat');

        expect($created->json('data'))->not->toHaveKey('credentials')
            ->and($created->json('data'))->not->toHaveKey('webhook_secret')
            ->and($created->json('data.config'))->not->toHaveKey('api_key')
            ->and($created->json('data.config'))->not->toHaveKey('client_secret')
            ->and($created->json('data.config.nested'))->not->toHaveKey('token')
            ->and($created->json('data.config.nested'))->not->toHaveKey('password');

        $secretStrings = [
            'rahasia-baru-partner-key-7a1c',
            'rahasia-baru-webhook-3d5e',
            'rahasia-config-key',
            'rahasia-client-secret',
            'rahasia-nested-token',
            'rahasia-nested-password',
            'rahasia-partner-key-9f2c',
            'rahasia-webhook-8b1d',
        ];

        foreach ($secretStrings as $secret) {
            expect($created->getContent())->not->toContain($secret);
        }

        $newConnection = MarketplaceConnection::query()
            ->where('ulid', $created->json('data.ulid'))
            ->firstOrFail();

        $list = getJson('/api/marketplace/connections')->assertOk();
        $show = getJson("/api/marketplace/connections/{$newConnection->ulid}")->assertOk();

        foreach ([$list, $show] as $response) {
            expect($response->getContent())
                ->not->toContain('rahasia-baru-partner-key-7a1c')
                ->not->toContain('rahasia-baru-webhook-3d5e')
                ->not->toContain('rahasia-config-key')
                ->not->toContain('rahasia-nested-token');
        }

        $rawCredentials = DB::table('marketplace_connections')->where('id', $newConnection->id)->value('credentials');
        $rawSecret = DB::table('marketplace_connections')->where('id', $newConnection->id)->value('webhook_secret');

        expect($rawCredentials)->toBeString()
            ->and($rawCredentials)->not->toContain('rahasia-baru-partner-key-7a1c')
            ->and($rawSecret)->toBeString()
            ->and($rawSecret)->not->toContain('rahasia-baru-webhook-3d5e')
            ->and($newConnection->toArray())->not->toHaveKey('credentials')
            ->and($newConnection->toArray())->not->toHaveKey('webhook_secret');

        $updated = putJson("/api/marketplace/connections/{$newConnection->ulid}", [
            'name' => 'Toko Rahasia Diperbarui',
            'credentials' => [
                'partner_id' => '300456789',
                'partner_key' => '',
            ],
            'webhook_secret' => '',
            'config' => [
                'sync_stock' => false,
                'sync_price' => true,
                'sync_orders' => false,
            ],
        ]);

        $updated->assertOk()
            ->assertJsonPath('data.name', 'Toko Rahasia Diperbarui')
            ->assertJsonPath('data.has_credentials', true)
            ->assertJsonPath('data.has_webhook_secret', true)
            ->assertJsonPath('data.config.sync_stock', false);

        foreach ($secretStrings as $secret) {
            expect($updated->getContent())->not->toContain($secret);
        }

        $newConnection->refresh();

        expect($newConnection->credentials)->toMatchArray([
            'partner_id' => '300456789',
            'partner_key' => 'rahasia-baru-partner-key-7a1c',
        ])->and($newConnection->webhook_secret)->toBe('rahasia-baru-webhook-3d5e');

        $patched = patchJson("/api/marketplace/connections/{$newConnection->ulid}", [
            'webhook_secret' => 'rahasia-webhook-patch-6c7d',
        ])->assertOk();

        expect($patched->getContent())->not->toContain('rahasia-webhook-patch-6c7d')
            ->and($newConnection->fresh()->webhook_secret)->toBe('rahasia-webhook-patch-6c7d');

        $logs = getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs")->assertOk();

        expect($logs->getContent())
            ->not->toContain('rahasia-partner-key-9f2c')
            ->not->toContain('rahasia-webhook-8b1d');
    });
});

describe('pembatasan izin Marketplace', function () {
    it('menolak pengguna tanpa izin dan pengguna lihat-saja pada seluruh endpoint', function () {
        $world = marketplaceSecurityWorld();
        $connection = marketplaceSecurityConnection($world['branchA1']);
        $product = marketplaceSecurityProduct($world['branchA1']);
        $mapping = marketplaceSecurityMapping($connection, $product);
        $adapter = new FakeMarketplaceAdapter;
        marketplaceSecurityBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        Sanctum::actingAs(createTestUserWithPermissions([]));

        getJson('/api/marketplace/connections')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'permission.denied');
        getJson("/api/marketplace/connections/{$connection->ulid}")->assertForbidden();
        getJson("/api/marketplace/connections/{$connection->ulid}/product-mappings")->assertForbidden();
        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs")->assertForbidden();
        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Tidak Boleh',
        ])->assertForbidden();
        putJson("/api/marketplace/connections/{$connection->ulid}", ['name' => 'Tidak Boleh'])->assertForbidden();
        patchJson("/api/marketplace/connections/{$connection->ulid}", ['is_active' => false])->assertForbidden();
        deleteJson("/api/marketplace/connections/{$connection->ulid}")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/test-connection")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-TIDAK-BOLEH',
        ])->assertForbidden();
        putJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$mapping->ulid}", [
            'external_sku' => 'SKU-TIDAK-BOLEH',
        ])->assertForbidden();
        deleteJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$mapping->ulid}")
            ->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/sync-stock")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/sync-prices")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/sync-orders")->assertForbidden();

        Sanctum::actingAs(createTestUserWithPermissions([
            'marketplace_connection',
            'view_all_branches',
        ]));

        getJson('/api/marketplace/connections')->assertOk();
        getJson("/api/marketplace/connections/{$connection->ulid}")->assertOk();
        getJson("/api/marketplace/connections/{$connection->ulid}/product-mappings")->assertOk();
        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs")->assertOk();

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Tidak Boleh',
        ])->assertForbidden();
        putJson("/api/marketplace/connections/{$connection->ulid}", ['name' => 'Tidak Boleh'])->assertForbidden();
        deleteJson("/api/marketplace/connections/{$connection->ulid}")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/test-connection")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/sync-stock")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/sync-prices")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/sync-orders")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-LIHAT-SAJA',
        ])->assertForbidden();

        expect($adapter->stockPushes)->toBe([])
            ->and(MarketplaceProductMapping::query()->whereKey($mapping->id)->exists())->toBeTrue();
    });

    it('memeriksa izin turunan create, edit, delete, dan sync secara terpisah', function () {
        $world = marketplaceSecurityWorld();
        $adapter = new FakeMarketplaceAdapter;
        marketplaceSecurityBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);
        $product = marketplaceSecurityProduct($world['branchA1']);

        Sanctum::actingAs(marketplaceSecurityUser($world['branchA1'], [
            'marketplace_connection',
            'marketplace_connection.create',
        ]));

        $created = postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Izin Create',
        ])->assertCreated();
        $createdUlid = $created->json('data.ulid');

        $mapping = postJson("/api/marketplace/connections/{$createdUlid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-IZIN-CREATE',
        ])->assertCreated();
        $mappingUlid = $mapping->json('data.ulid');

        putJson("/api/marketplace/connections/{$createdUlid}", ['name' => 'Tidak Boleh'])->assertForbidden();
        patchJson("/api/marketplace/connections/{$createdUlid}", ['is_active' => false])->assertForbidden();
        deleteJson("/api/marketplace/connections/{$createdUlid}")->assertForbidden();
        postJson("/api/marketplace/connections/{$createdUlid}/test-connection")->assertForbidden();
        putJson("/api/marketplace/connections/{$createdUlid}/product-mappings/{$mappingUlid}", [
            'external_sku' => 'SKU-TIDAK-BOLEH',
        ])->assertForbidden();
        deleteJson("/api/marketplace/connections/{$createdUlid}/product-mappings/{$mappingUlid}")
            ->assertForbidden();
        postJson("/api/marketplace/connections/{$createdUlid}/sync-stock")->assertForbidden();

        Sanctum::actingAs(marketplaceSecurityUser($world['branchA1'], [
            'marketplace_connection',
            'marketplace_connection.edit',
        ]));

        putJson("/api/marketplace/connections/{$createdUlid}", [
            'name' => 'Toko Izin Edit',
            'branch_id' => $world['branchA1']->id,
        ])->assertOk()->assertJsonPath('data.name', 'Toko Izin Edit');
        patchJson("/api/marketplace/connections/{$createdUlid}", [
            'config' => ['sync_stock' => false],
        ])->assertOk()->assertJsonPath('data.config.sync_stock', false);
        postJson("/api/marketplace/connections/{$createdUlid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', true);
        putJson("/api/marketplace/connections/{$createdUlid}/product-mappings/{$mappingUlid}", [
            'external_sku' => 'SKU-IZIN-EDIT',
        ])->assertOk()->assertJsonPath('data.external_sku', 'SKU-IZIN-EDIT');
        patchJson("/api/marketplace/connections/{$createdUlid}/product-mappings/{$mappingUlid}", [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.is_active', false);

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Tidak Boleh',
        ])->assertForbidden();
        postJson("/api/marketplace/connections/{$createdUlid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-TIDAK-BOLEH',
        ])->assertForbidden();
        deleteJson("/api/marketplace/connections/{$createdUlid}")->assertForbidden();
        deleteJson("/api/marketplace/connections/{$createdUlid}/product-mappings/{$mappingUlid}")
            ->assertForbidden();
        postJson("/api/marketplace/connections/{$createdUlid}/sync-stock")->assertForbidden();

        Sanctum::actingAs(marketplaceSecurityUser($world['branchA1'], [
            'marketplace_connection',
            'marketplace_connection.sync',
        ]));

        postJson("/api/marketplace/connections/{$createdUlid}/sync-stock")
            ->assertOk()
            ->assertJsonPath('data.total', 0);
        postJson("/api/marketplace/connections/{$createdUlid}/sync-prices")
            ->assertOk()
            ->assertJsonPath('data.total', 0);
        postJson("/api/marketplace/connections/{$createdUlid}/sync-orders")
            ->assertOk()
            ->assertJsonPath('data.fetched', 0)
            ->assertJsonPath('data.imported', 0);
        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Tidak Boleh',
        ])->assertForbidden();
        putJson("/api/marketplace/connections/{$createdUlid}", ['name' => 'Tidak Boleh'])->assertForbidden();
        deleteJson("/api/marketplace/connections/{$createdUlid}")->assertForbidden();
        postJson("/api/marketplace/connections/{$createdUlid}/test-connection")->assertForbidden();

        Sanctum::actingAs(marketplaceSecurityUser($world['branchA1'], [
            'marketplace_connection',
            'marketplace_connection.delete',
        ]));

        $guardConnection = marketplaceSecurityConnection($world['branchA1'], ['name' => 'Toko Penjaga Izin']);

        postJson("/api/marketplace/connections/{$guardConnection->ulid}/sync-stock")->assertForbidden();
        postJson("/api/marketplace/connections/{$guardConnection->ulid}/test-connection")->assertForbidden();
        putJson("/api/marketplace/connections/{$guardConnection->ulid}", ['name' => 'Tidak Boleh'])->assertForbidden();
        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Tidak Boleh',
        ])->assertForbidden();

        deleteJson("/api/marketplace/connections/{$createdUlid}/product-mappings/{$mappingUlid}")
            ->assertNoContent();
        deleteJson("/api/marketplace/connections/{$createdUlid}")->assertNoContent();
    });
});

describe('idempotensi dan kegagalan sinkronisasi Marketplace', function () {
    it('idempoten saat webhook dan tarik pesanan mengirim pesanan eksternal yang sama', function () {
        $world = marketplaceSecurityWorld();
        $connection = marketplaceSecurityConnection($world['branchA1']);
        $product = marketplaceSecurityProduct($world['branchA1']);
        marketplaceSecurityMapping($connection, $product, [
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
        ]);

        $order = marketplaceSecurityOrder(['external_order_id' => 'ORD-IDEM-001']);
        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = marketplaceSecurityHmacVerifier();
        $adapter->orders = [$order];
        $adapter->fetchedOrders = [$order];
        marketplaceSecurityBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $body = json_encode($order, JSON_THROW_ON_ERROR);
        $signature = marketplaceSecuritySign($body, (string) $connection->webhook_secret);
        $uri = "/api/webhooks/marketplace/{$connection->ulid}";

        marketplaceSecurityPostRaw($uri, $order, $signature)
            ->assertOk()
            ->assertJsonPath('processed', 1);

        $shippedOrder = marketplaceSecurityOrder([
            'external_order_id' => 'ORD-IDEM-001',
            'external_status' => 'shipped',
        ]);
        $adapter->orders = [$shippedOrder];
        $shippedBody = json_encode($shippedOrder, JSON_THROW_ON_ERROR);

        marketplaceSecurityPostRaw($uri, $shippedOrder, marketplaceSecuritySign($shippedBody, (string) $connection->webhook_secret))
            ->assertOk()
            ->assertJsonPath('processed', 1);

        $mapping = MarketplaceOrderMapping::query()->firstOrFail();
        $latestLog = MarketplaceSyncLog::query()->orderByDesc('id')->firstOrFail();

        expect(SalesOrder::query()->count())->toBe(1)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(1)
            ->and(Customer::query()->count())->toBe(1)
            ->and($mapping->external_status)->toBe('shipped')
            ->and($mapping->sales_order_id)->not->toBeNull()
            ->and($latestLog->payload['duplicate'])->toBeTrue()
            ->and(SalesOrder::query()->with('items')->firstOrFail()->items)->toHaveCount(1);

        Sanctum::actingAs(marketplaceSecurityFullUser($world['branchA1']));

        postJson("/api/marketplace/connections/{$connection->ulid}/sync-orders")
            ->assertOk()
            ->assertJsonPath('data.fetched', 1)
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.mappings.0.external_order_id', 'ORD-IDEM-001');

        $latestLog = MarketplaceSyncLog::query()->orderByDesc('id')->firstOrFail();

        expect(SalesOrder::query()->count())->toBe(1)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(1)
            ->and(Customer::query()->count())->toBe(1)
            ->and($latestLog->payload['duplicate'])->toBeTrue()
            ->and(SalesOrder::query()->with('items')->firstOrFail()->items)->toHaveCount(1);
    });

    it('mencatat kegagalan stok, harga, tarik pesanan, dan webhook pada log', function () {
        $world = marketplaceSecurityWorld();
        $connection = marketplaceSecurityConnection($world['branchA1']);
        $product = marketplaceSecurityProduct($world['branchA1']);
        marketplaceSecurityMapping($connection, $product, [
            'external_product_id' => 'MP-OK',
            'external_sku' => 'SKU-OK',
        ]);
        $failedMapping = marketplaceSecurityMapping($connection, $product, [
            'external_product_id' => 'MP-FAIL',
            'external_sku' => 'SKU-FAIL',
        ]);

        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = marketplaceSecurityHmacVerifier();
        $adapter->stockResults['MP-FAIL'] = false;
        $adapter->priceResults['MP-FAIL'] = new RuntimeException('Provider timeout');
        $adapter->fetchOrdersException = new RuntimeException('Marketplace API down');
        $adapter->parseOrderWebhookException = new RuntimeException('Payload rusak');
        marketplaceSecurityBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        Sanctum::actingAs(marketplaceSecurityFullUser($world['branchA1']));

        postJson("/api/marketplace/connections/{$connection->ulid}/sync-stock")
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.success', 1)
            ->assertJsonPath('data.failed', 1);

        $stockFailedLog = MarketplaceSyncLog::query()
            ->where('entity_type', 'stock')
            ->where('status', MarketplaceSyncLog::STATUS_FAILED)
            ->firstOrFail();

        expect($stockFailedLog->entity_id)->toBe($failedMapping->id)
            ->and($stockFailedLog->message)->toBe('Marketplace rejected stock update.');

        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs?direction=outbound&status=failed&entity_type=stock")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $stockFailedLog->id);

        postJson("/api/marketplace/connections/{$connection->ulid}/sync-prices")
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.success', 1)
            ->assertJsonPath('data.failed', 1);

        $priceFailedLog = MarketplaceSyncLog::query()
            ->where('entity_type', 'price')
            ->where('status', MarketplaceSyncLog::STATUS_FAILED)
            ->firstOrFail();

        expect($priceFailedLog->entity_id)->toBe($failedMapping->id)
            ->and($priceFailedLog->message)->toBe('Provider timeout');

        postJson("/api/marketplace/connections/{$connection->ulid}/sync-orders")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'marketplace.sync_failed');

        $fetchFailedLog = MarketplaceSyncLog::query()
            ->where('direction', MarketplaceSyncLog::DIRECTION_INBOUND)
            ->where('entity_type', 'order')
            ->where('status', MarketplaceSyncLog::STATUS_FAILED)
            ->firstOrFail();

        expect($fetchFailedLog->message)->toContain('Marketplace API down')
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(SalesOrder::query()->count())->toBe(0);

        $payload = marketplaceSecurityOrder(['external_order_id' => 'ORD-PARSE-FAIL-001']);
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        marketplaceSecurityPostRaw(
            "/api/webhooks/marketplace/{$connection->ulid}",
            $payload,
            marketplaceSecuritySign($body, (string) $connection->webhook_secret),
        )->assertStatus(500)->assertJsonPath('message', 'Webhook processing failed.');

        $parseFailedLog = MarketplaceSyncLog::query()->orderByDesc('id')->firstOrFail();

        expect($parseFailedLog->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($parseFailedLog->message)->toContain('Payload rusak')
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(SalesOrder::query()->count())->toBe(0);

        $logsResponse = getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs?per_page=100")
            ->assertOk()
            ->assertJsonCount(6, 'data');

        expect($logsResponse->getContent())
            ->not->toContain((string) $connection->webhook_secret)
            ->not->toContain(json_encode($connection->credentials, JSON_THROW_ON_ERROR));
    });
});

describe('koneksi tidak dikenal, nonaktif, dan provider tanpa adapter Marketplace', function () {
    it('menangani koneksi tidak dikenal, nonaktif, dan tanpa adapter dengan aman', function () {
        $world = marketplaceSecurityWorld();
        $active = marketplaceSecurityConnection($world['branchA1'], ['name' => 'Toko Aktif']);
        $inactive = marketplaceSecurityConnection($world['branchA1'], [
            'name' => 'Toko Nonaktif',
            'is_active' => false,
        ]);
        $unsupported = marketplaceSecurityConnection($world['branchA1'], [
            'name' => 'Toko Tanpa Adapter',
            'provider' => MarketplaceConnection::PROVIDER_OTHER,
        ]);
        $product = marketplaceSecurityProduct($world['branchA1']);
        marketplaceSecurityMapping($active, $product, [
            'external_product_id' => 'MP-AKTIF',
            'external_sku' => 'SKU-AKTIF',
        ]);
        $adapter = new FakeMarketplaceAdapter;
        marketplaceSecurityBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        Sanctum::actingAs(marketplaceSecurityFullUser($world['branchA1']));

        $unknownUlid = (string) Str::ulid();

        getJson("/api/marketplace/connections/{$unknownUlid}")->assertNotFound();
        putJson("/api/marketplace/connections/{$unknownUlid}", ['name' => 'Tidak Ada'])->assertNotFound();
        patchJson("/api/marketplace/connections/{$unknownUlid}", ['is_active' => false])->assertNotFound();
        deleteJson("/api/marketplace/connections/{$unknownUlid}")->assertNotFound();
        postJson("/api/marketplace/connections/{$unknownUlid}/test-connection")->assertNotFound();
        getJson("/api/marketplace/connections/{$unknownUlid}/product-mappings")->assertNotFound();
        getJson("/api/marketplace/connections/{$unknownUlid}/sync-logs")->assertNotFound();
        postJson("/api/marketplace/connections/{$unknownUlid}/sync-stock")->assertNotFound();

        config(['ulid.numeric_route_fallback' => false]);

        getJson("/api/marketplace/connections/{$active->id}")->assertNotFound();
        getJson('/api/marketplace/connections/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();

        config(['ulid.numeric_route_fallback' => true]);

        getJson("/api/marketplace/connections/{$inactive->ulid}")->assertOk();
        postJson("/api/marketplace/connections/{$inactive->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', false);
        postJson("/api/marketplace/connections/{$inactive->ulid}/sync-stock")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'marketplace.sync_failed');
        postJson("/api/marketplace/connections/{$inactive->ulid}/sync-prices")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'marketplace.sync_failed');
        postJson("/api/marketplace/connections/{$inactive->ulid}/sync-orders")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'marketplace.sync_failed');

        postJson("/api/marketplace/connections/{$unsupported->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', false);
        postJson("/api/marketplace/connections/{$unsupported->ulid}/sync-stock")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'marketplace.sync_failed');
        postJson("/api/marketplace/connections/{$unsupported->ulid}/sync-orders")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'marketplace.sync_failed');

        marketplaceSecurityPostRaw(
            "/api/webhooks/marketplace/{$inactive->ulid}",
            marketplaceSecurityOrder(),
            'signature',
        )->assertNotFound();
        marketplaceSecurityPostRaw(
            "/api/webhooks/marketplace/{$unsupported->ulid}",
            marketplaceSecurityOrder(),
            'signature',
        )->assertNotFound();
        marketplaceSecurityPostRaw(
            "/api/webhooks/marketplace/{$unknownUlid}",
            marketplaceSecurityOrder(),
            'signature',
        )->assertNotFound();

        expect($adapter->stockPushes)->toBe([])
            ->and($adapter->pricePushes)->toBe([])
            ->and($adapter->testConnectionCalls)->toBe(0)
            ->and(MarketplaceSyncLog::query()->count())->toBe(0)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(SalesOrder::query()->count())->toBe(0);
    });
});

describe('hardening nilai numerik Marketplace', function () {
    it('menolak kuantitas dan harga tidak terhingga tanpa menggagalkan impor pesanan', function () {
        $world = marketplaceSecurityWorld();
        $connection = marketplaceSecurityConnection($world['branchA1']);
        $product = marketplaceSecurityProduct($world['branchA1'], ['selling_price' => 150000]);
        marketplaceSecurityMapping($connection, $product, [
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
        ]);

        $adapter = new FakeMarketplaceAdapter;
        $adapter->verifyWebhook = marketplaceSecurityHmacVerifier();
        $adapter->orders = [marketplaceSecurityOrder([
            'external_order_id' => 'ORD-FINITE-001',
            'items' => [
                [
                    'external_product_id' => 'MP-0001',
                    'external_sku' => 'SKU-0001',
                    'description' => 'Kuantitas tidak valid',
                    'quantity' => '1e309',
                    'unit_price' => 150000,
                ],
                [
                    'external_product_id' => 'MP-0001',
                    'external_sku' => 'SKU-0001',
                    'description' => 'Harga tidak valid',
                    'quantity' => 1,
                    'unit_price' => '1e309',
                ],
            ],
        ])];
        marketplaceSecurityBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        $payload = $adapter->orders[0];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        marketplaceSecurityPostRaw(
            "/api/webhooks/marketplace/{$connection->ulid}",
            $payload,
            marketplaceSecuritySign($body, (string) $connection->webhook_secret),
        )->assertOk()->assertJsonPath('processed', 1);

        $mapping = MarketplaceOrderMapping::query()->firstOrFail();
        $order = SalesOrder::query()->with('items')->findOrFail($mapping->sales_order_id);
        $item = $order->items->firstOrFail();

        expect($mapping->metadata['unmapped_items'])->toHaveCount(1)
            ->and($mapping->metadata['unmapped_items'][0]['reason'])->toBe('invalid_quantity')
            ->and($order->items)->toHaveCount(1)
            ->and($item->description)->toBe('Harga tidak valid')
            ->and($item->quantity)->toBe('1.00')
            ->and($item->unit_price)->toBe('150000.00')
            ->and($item->price_source)->toBe(SalesOrderItem::PRICE_SOURCE_CATALOG_DEFAULT);
    });
});

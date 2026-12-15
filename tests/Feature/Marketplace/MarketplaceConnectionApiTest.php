<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\User;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
 * @param  array<int, string>  $extraPermissions
 */
function marketplaceConnectionApiFullUser(array $extraPermissions = []): User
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

function marketplaceConnectionApiViewUser(): User
{
    return createTestUserWithPermissions(['marketplace_connection', 'view_all_branches']);
}

/**
 * @param  array<int, string>  $basePermissions
 * @param  array<int, string>  $extraPermissions
 */
function marketplaceConnectionApiBranchUser(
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
function marketplaceConnectionApiWorld(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function marketplaceConnectionApiConnection(Branch $branch, array $overrides = []): MarketplaceConnection
{
    return MarketplaceConnection::factory()->forBranch($branch)->create(array_merge([
        'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
        'name' => 'Toko ' . uniqid(),
    ], $overrides));
}

function marketplaceConnectionApiBindAdapter(string $provider, FakeMarketplaceAdapter $adapter): void
{
    $manager = app(MarketplaceAdapterManager::class);
    $manager->extend($provider, fn (Container $container): MarketplaceAdapter => $adapter);
    app()->instance(MarketplaceAdapterManager::class, $manager);
}

describe('koneksi marketplace API', function () {
    it('membuat koneksi dengan kredensial write-only tanpa pernah mengembalikan rahasia', function () {
        [$company, $branch] = marketplaceConnectionApiWorld();
        Sanctum::actingAs(marketplaceConnectionApiFullUser());

        $response = postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Resmi Nusantara',
            'branch_id' => $branch->id,
            'credentials' => [
                'partner_id' => '1234567',
                'partner_key' => 'rahasia-partner-key-xyz',
                'shop_id' => '998877',
            ],
            'webhook_secret' => 'rahasia-webhook-xyz',
            'config' => [
                'sync_stock' => true,
                'sync_price' => false,
                'api_key' => 'rahasia-config-key',
            ],
            'is_active' => true,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Toko Resmi Nusantara')
            ->assertJsonPath('data.provider', MarketplaceConnection::PROVIDER_SHOPEE)
            ->assertJsonPath('data.branch_id', $branch->id)
            ->assertJsonPath('data.company_id', $company->id)
            ->assertJsonPath('data.has_credentials', true)
            ->assertJsonPath('data.has_webhook_secret', true)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.config.sync_stock', true)
            ->assertJsonPath('data.product_mappings_count', 0)
            ->assertJsonPath('data.sync_logs_count', 0);

        expect($response->json('data'))->not->toHaveKey('credentials')
            ->and($response->json('data'))->not->toHaveKey('webhook_secret')
            ->and($response->json('data.config'))->not->toHaveKey('api_key')
            ->and($response->getContent())->not->toContain('rahasia-partner-key-xyz')
            ->and($response->getContent())->not->toContain('rahasia-webhook-xyz')
            ->and($response->getContent())->not->toContain('rahasia-config-key');

        $connection = MarketplaceConnection::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

        expect($connection->credentials)->toMatchArray([
            'partner_id' => '1234567',
            'partner_key' => 'rahasia-partner-key-xyz',
            'shop_id' => '998877',
        ])->and($connection->webhook_secret)->toBe('rahasia-webhook-xyz');

        $list = getJson('/api/marketplace/connections')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $connection->ulid);

        expect($list->getContent())->not->toContain('rahasia-partner-key-xyz')
            ->and($list->getContent())->not->toContain('rahasia-webhook-xyz');

        $show = getJson("/api/marketplace/connections/{$connection->ulid}")->assertOk()
            ->assertJsonPath('data.ulid', $connection->ulid)
            ->assertJsonPath('data.has_credentials', true);

        expect($show->json('data'))->not->toHaveKey('credentials')
            ->and($show->json('data'))->not->toHaveKey('webhook_secret')
            ->and($show->getContent())->not->toContain('rahasia-partner-key-xyz');
    });

    it('memvalidasi provider, nama duplikat per perusahaan+provider, dan tipe payload', function () {
        [, $branch] = marketplaceConnectionApiWorld();
        Sanctum::actingAs(marketplaceConnectionApiFullUser());

        postJson('/api/marketplace/connections', [
            'provider' => 'unknown_marketplace',
            'name' => 'Toko Validasi',
        ])->assertStatus(422)->assertJsonValidationErrors('provider');

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
        ])->assertStatus(422)->assertJsonValidationErrors('name');

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Tipe Salah',
            'branch_id' => $branch->id,
            'credentials' => 'bukan-array',
            'config' => 'bukan-array',
            'is_active' => 'mungkin',
        ])->assertStatus(422)->assertJsonValidationErrors(['credentials', 'config', 'is_active']);

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Pertama',
            'branch_id' => $branch->id,
        ])->assertCreated();

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Pertama',
            'branch_id' => $branch->id,
        ])->assertStatus(422)->assertJsonValidationErrors('name');

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_TOKOPEDIA,
            'name' => 'Toko Pertama',
            'branch_id' => $branch->id,
        ])->assertCreated();

        expect(MarketplaceConnection::query()->count())->toBe(2);
    });

    it('memperbarui koneksi dan mempertahankan kredensial/rahasia yang kosong', function () {
        [, $branch] = marketplaceConnectionApiWorld();
        $connection = marketplaceConnectionApiConnection($branch, [
            'name' => 'Toko Lama',
            'credentials' => [
                'partner_id' => '111',
                'partner_key' => 'rahasia-lama',
            ],
            'webhook_secret' => 'whsec-lama',
            'config' => ['sync_stock' => true, 'sync_price' => true],
        ]);
        Sanctum::actingAs(marketplaceConnectionApiFullUser());

        $response = putJson("/api/marketplace/connections/{$connection->ulid}", [
            'name' => 'Toko Baru',
            'credentials' => [
                'partner_id' => 'partner-id-baru-222',
                'partner_key' => '',
            ],
            'webhook_secret' => '',
            'config' => ['sync_stock' => false],
            'is_active' => false,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'Toko Baru')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.config.sync_stock', false)
            ->assertJsonPath('data.has_credentials', true)
            ->assertJsonPath('data.has_webhook_secret', true);

        expect($response->json('data'))->not->toHaveKey('credentials')
            ->and($response->getContent())->not->toContain('partner-id-baru-222')
            ->and($response->getContent())->not->toContain('whsec-lama');

        $connection->refresh();

        expect($connection->credentials)->toMatchArray([
            'partner_id' => 'partner-id-baru-222',
            'partner_key' => 'rahasia-lama',
        ])->and($connection->webhook_secret)->toBe('whsec-lama');

        $patched = patchJson("/api/marketplace/connections/{$connection->ulid}", [
            'name' => 'Toko Baru Sekali',
            'webhook_secret' => 'whsec-baru',
        ]);

        $patched->assertOk()->assertJsonPath('data.name', 'Toko Baru Sekali');

        expect($patched->getContent())->not->toContain('whsec-baru');

        $connection->refresh();

        expect($connection->webhook_secret)->toBe('whsec-baru');
    });

    it('menormalkan branch_id string numerik menjadi integer', function () {
        [$company, $branch] = marketplaceConnectionApiWorld();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
        Sanctum::actingAs(marketplaceConnectionApiFullUser());

        $created = postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Branch String',
            'branch_id' => (string) $branch->id,
        ])->assertCreated()
            ->assertJsonPath('data.branch_id', $branch->id);

        $connection = MarketplaceConnection::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();

        expect($connection->branch_id)->toBe($branch->id);

        putJson("/api/marketplace/connections/{$connection->ulid}", [
            'branch_id' => (string) $otherBranch->id,
        ])->assertOk()
            ->assertJsonPath('data.branch_id', $otherBranch->id);

        expect($connection->fresh()->branch_id)->toBe($otherBranch->id);
    });

    it('menghapus koneksi beserta pemetaan dan log sinkronisasinya', function () {
        [, $branch] = marketplaceConnectionApiWorld();
        $connection = marketplaceConnectionApiConnection($branch);
        $mapping = MarketplaceProductMapping::factory()->forConnection($connection)->create();
        $log = MarketplaceSyncLog::factory()->forConnection($connection)->create();
        Sanctum::actingAs(marketplaceConnectionApiFullUser());

        deleteJson("/api/marketplace/connections/{$connection->ulid}")->assertNoContent();

        expect(MarketplaceConnection::query()->whereKey($connection->id)->exists())->toBeFalse()
            ->and(MarketplaceProductMapping::query()->whereKey($mapping->id)->exists())->toBeFalse()
            ->and(MarketplaceSyncLog::query()->whereKey($log->id)->exists())->toBeFalse();
    });

    it('menguji koneksi lewat adapter palsu dan menangani kegagalan serta koneksi nonaktif', function () {
        [, $branch] = marketplaceConnectionApiWorld();
        $connection = marketplaceConnectionApiConnection($branch);
        $inactive = marketplaceConnectionApiConnection($branch, ['is_active' => false]);
        $unsupported = marketplaceConnectionApiConnection($branch, [
            'provider' => MarketplaceConnection::PROVIDER_OTHER,
        ]);
        $adapter = new FakeMarketplaceAdapter;
        marketplaceConnectionApiBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);
        Sanctum::actingAs(marketplaceConnectionApiFullUser());

        postJson("/api/marketplace/connections/{$connection->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', true);

        expect($adapter->testConnectionCalls)->toBe(1);

        $adapter->testConnectionResult = false;

        postJson("/api/marketplace/connections/{$connection->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', false);

        postJson("/api/marketplace/connections/{$inactive->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', false);

        postJson("/api/marketplace/connections/{$unsupported->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', false);
    });

    it('memfilter daftar koneksi berdasarkan pencarian, provider, status, dan cabang', function () {
        [$company, $branch] = marketplaceConnectionApiWorld();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
        $shopee = marketplaceConnectionApiConnection($branch, ['name' => 'Toko Shopee Utama']);
        marketplaceConnectionApiConnection($branch, [
            'provider' => MarketplaceConnection::PROVIDER_TOKOPEDIA,
            'name' => 'Toko Tokopedia Utama',
            'is_active' => false,
        ]);
        marketplaceConnectionApiConnection($otherBranch, ['name' => 'Toko Cabang Lain']);
        Sanctum::actingAs(marketplaceConnectionApiFullUser());

        getJson('/api/marketplace/connections?q=Shopee')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $shopee->ulid);

        getJson('/api/marketplace/connections?provider=tokopedia')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        getJson('/api/marketplace/connections?is_active=0')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        getJson("/api/marketplace/connections?branch_id={$otherBranch->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Toko Cabang Lain');
    });

    it('membatasi daftar, detail, dan mutasi pada cabang serta perusahaan pengguna', function () {
        [$company, $ownBranch] = marketplaceConnectionApiWorld();
        $foreignBranch = Branch::factory()->create(['company_id' => $company->id]);
        $foreignCompany = Company::factory()->create(['is_default' => false]);
        $foreignCompanyBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);

        $own = marketplaceConnectionApiConnection($ownBranch, ['name' => 'Koneksi Sendiri']);
        $otherBranchConnection = marketplaceConnectionApiConnection($foreignBranch, ['name' => 'Koneksi Cabang Lain']);
        $otherCompanyConnection = marketplaceConnectionApiConnection($foreignCompanyBranch, ['name' => 'Koneksi Perusahaan Lain']);

        Sanctum::actingAs(marketplaceConnectionApiBranchUser($ownBranch->id));

        getJson('/api/marketplace/connections')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $own->ulid);

        getJson("/api/marketplace/connections/{$own->ulid}")->assertOk();
        getJson("/api/marketplace/connections/{$otherBranchConnection->ulid}")->assertNotFound();
        getJson("/api/marketplace/connections/{$otherCompanyConnection->ulid}")->assertForbidden();

        putJson("/api/marketplace/connections/{$otherBranchConnection->ulid}", ['name' => 'Coba Ubah'])
            ->assertNotFound();
        deleteJson("/api/marketplace/connections/{$otherBranchConnection->ulid}")->assertNotFound();
        postJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/test-connection")
            ->assertNotFound();

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Koneksi Baru Cabang',
            'branch_id' => $foreignBranch->id,
        ])->assertNotFound();

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Koneksi Baru Cabang Sendiri',
        ])->assertCreated()
            ->assertJsonPath('data.branch_id', $ownBranch->id)
            ->assertJsonPath('data.company_id', $company->id);

        getJson('/api/marketplace/connections?branch_id=' . $foreignBranch->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');
    });

    it('menolak akses tanpa izin dan membatasi aksi untuk pengguna lihat-saja', function () {
        [, $branch] = marketplaceConnectionApiWorld();
        $connection = marketplaceConnectionApiConnection($branch);

        Sanctum::actingAs(createTestUserWithPermissions([]));

        getJson('/api/marketplace/connections')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'permission.denied');

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Tidak Boleh',
        ])->assertForbidden();

        Sanctum::actingAs(marketplaceConnectionApiViewUser());

        getJson('/api/marketplace/connections')->assertOk();
        getJson("/api/marketplace/connections/{$connection->ulid}")->assertOk();
        getJson("/api/marketplace/connections/{$connection->ulid}/product-mappings")->assertOk();
        getJson("/api/marketplace/connections/{$connection->ulid}/sync-logs")->assertOk();

        postJson('/api/marketplace/connections', [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Tidak Boleh',
        ])->assertForbidden();
        putJson("/api/marketplace/connections/{$connection->ulid}", ['name' => 'Tidak Boleh'])
            ->assertForbidden();
        deleteJson("/api/marketplace/connections/{$connection->ulid}")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/test-connection")->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => 1,
            'external_product_id' => 'MP-1',
        ])->assertForbidden();
        postJson("/api/marketplace/connections/{$connection->ulid}/sync-stock")->assertForbidden();
    });
});

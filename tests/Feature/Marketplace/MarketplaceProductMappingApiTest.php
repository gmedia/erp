<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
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
function marketplaceMappingApiFullUser(array $extraPermissions = []): User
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

function marketplaceMappingApiViewUser(): User
{
    return createTestUserWithPermissions(['marketplace_connection', 'view_all_branches']);
}

/**
 * @param  array<int, string>  $basePermissions
 * @param  array<int, string>  $extraPermissions
 */
function marketplaceMappingApiBranchUser(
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
function marketplaceMappingApiWorld(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function marketplaceMappingApiConnection(Branch $branch, string $name = ''): MarketplaceConnection
{
    return MarketplaceConnection::factory()->forBranch($branch)->create([
        'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
        'name' => $name !== '' ? $name : 'Toko ' . uniqid(),
    ]);
}

function marketplaceMappingApiProduct(Branch $branch): Product
{
    return Product::factory()->create(['branch_id' => $branch->id]);
}

describe('pemetaan produk marketplace API', function () {
    it('membuat, memfilter, memperbarui, dan menghapus pemetaan produk', function () {
        [$company, $branch] = marketplaceMappingApiWorld();
        $connection = marketplaceMappingApiConnection($branch);
        $product = marketplaceMappingApiProduct($branch);
        $secondProduct = marketplaceMappingApiProduct($branch);
        Sanctum::actingAs(marketplaceMappingApiFullUser());

        $created = postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
            'is_active' => true,
        ]);

        $created->assertCreated()
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.external_product_id', 'MP-0001')
            ->assertJsonPath('data.external_sku', 'SKU-0001')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonPath('data.product.name', $product->name);

        $mapping = MarketplaceProductMapping::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();

        expect($mapping->marketplace_connection_id)->toBe($connection->id);

        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $secondProduct->id,
            'external_product_id' => 'MP-0002',
            'external_sku' => 'SKU-0002',
            'is_active' => false,
        ])->assertCreated();

        getJson("/api/marketplace/connections/{$connection->ulid}/product-mappings")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.external_product_id', 'MP-0002');

        getJson("/api/marketplace/connections/{$connection->ulid}/product-mappings?q=MP-0001")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $mapping->ulid);

        getJson("/api/marketplace/connections/{$connection->ulid}/product-mappings?is_active=0")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.external_product_id', 'MP-0002');

        getJson("/api/marketplace/connections/{$connection->ulid}/product-mappings?product_id={$product->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $mapping->ulid);

        $updated = putJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$mapping->ulid}", [
            'product_id' => $secondProduct->id,
            'external_product_id' => 'MP-0001-BARU',
            'external_sku' => 'SKU-BARU',
            'is_active' => false,
        ]);

        $updated->assertOk()
            ->assertJsonPath('data.product_id', $secondProduct->id)
            ->assertJsonPath('data.external_product_id', 'MP-0001-BARU')
            ->assertJsonPath('data.external_sku', 'SKU-BARU')
            ->assertJsonPath('data.is_active', false);

        patchJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$mapping->ulid}", [
            'external_sku' => 'SKU-PATCH',
        ])->assertOk()->assertJsonPath('data.external_sku', 'SKU-PATCH');

        deleteJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$mapping->ulid}")
            ->assertNoContent();

        expect(MarketplaceProductMapping::query()->whereKey($mapping->id)->exists())->toBeFalse();
    });

    it('menegakkan keunikan external_product_id per koneksi dan validasi payload', function () {
        [, $branch] = marketplaceMappingApiWorld();
        $connection = marketplaceMappingApiConnection($branch);
        $otherConnection = marketplaceMappingApiConnection($branch);
        $product = marketplaceMappingApiProduct($branch);
        Sanctum::actingAs(marketplaceMappingApiFullUser());

        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-UNIK',
            'external_sku' => 'SKU-UNIK',
        ])->assertCreated();

        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-UNIK',
        ])->assertStatus(422)->assertJsonValidationErrors('external_product_id');

        postJson("/api/marketplace/connections/{$otherConnection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-UNIK',
        ])->assertCreated();

        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'external_product_id' => 'MP-TANPA-PRODUK',
        ])->assertStatus(422)->assertJsonValidationErrors('product_id');

        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => 'abc',
            'external_product_id' => 'MP-INVALID',
        ])->assertStatus(422)->assertJsonValidationErrors('product_id');

        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => str_repeat('A', 256),
        ])->assertStatus(422)->assertJsonValidationErrors('external_product_id');

        $second = MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-KEDUA',
        ]);

        putJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$second->ulid}", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-UNIK',
        ])->assertStatus(422)->assertJsonValidationErrors('external_product_id');

        putJson("/api/marketplace/connections/{$connection->ulid}/product-mappings/{$second->ulid}", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-KEDUA',
        ])->assertOk();
    });

    it('menolak produk dari perusahaan lain dan pemetaan milik koneksi lain', function () {
        [$company, $branch] = marketplaceMappingApiWorld();
        $connection = marketplaceMappingApiConnection($branch);
        $otherConnection = marketplaceMappingApiConnection($branch);
        $foreignCompany = Company::factory()->create(['is_default' => false]);
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignProduct = Product::factory()->create(['branch_id' => $foreignBranch->id]);
        $mapping = MarketplaceProductMapping::factory()->forConnection($connection)->create();
        Sanctum::actingAs(marketplaceMappingApiFullUser());

        postJson("/api/marketplace/connections/{$connection->ulid}/product-mappings", [
            'product_id' => $foreignProduct->id,
            'external_product_id' => 'MP-LINTAS',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('product_id')
            ->assertJsonPath('errors.product_id.0', __('marketplace.product_company_mismatch'));

        putJson("/api/marketplace/connections/{$otherConnection->ulid}/product-mappings/{$mapping->ulid}", [
            'product_id' => $mapping->product_id,
            'external_product_id' => 'MP-SALAH-KONEKSI',
        ])->assertNotFound();

        deleteJson("/api/marketplace/connections/{$otherConnection->ulid}/product-mappings/{$mapping->ulid}")
            ->assertNotFound();

        expect(MarketplaceProductMapping::query()->whereKey($mapping->id)->exists())->toBeTrue()
            ->and($mapping->fresh()->external_product_id)->not->toBe('MP-SALAH-KONEKSI')
            ->and($company->id)->not->toBe($foreignCompany->id);
    });

    it('menormalkan company_id null legacy ke perusahaan default pada validasi produk', function () {
        [$company, $branch] = marketplaceMappingApiWorld();
        $foreignCompany = Company::factory()->create(['is_default' => false]);
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);

        $legacyConnection = MarketplaceConnection::factory()->forBranch($branch)->create([
            'company_id' => null,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Legacy ' . uniqid(),
        ]);
        $legacyProduct = marketplaceMappingApiProduct($branch);
        $legacyProduct->forceFill(['company_id' => null])->save();
        $foreignProductSameBranch = marketplaceMappingApiProduct($branch);
        $foreignProductSameBranch->forceFill(['company_id' => $foreignCompany->id])->save();

        Sanctum::actingAs(marketplaceMappingApiFullUser());

        postJson("/api/marketplace/connections/{$legacyConnection->ulid}/product-mappings", [
            'product_id' => $legacyProduct->id,
            'external_product_id' => 'MP-LEGACY-NULL',
        ])->assertCreated();

        postJson("/api/marketplace/connections/{$legacyConnection->ulid}/product-mappings", [
            'product_id' => $foreignProductSameBranch->id,
            'external_product_id' => 'MP-LEGACY-FOREIGN',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('product_id')
            ->assertJsonPath('errors.product_id.0', __('marketplace.product_company_mismatch'));

        $foreignConnection = MarketplaceConnection::factory()->forBranch($foreignBranch)->create([
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Asing ' . uniqid(),
        ]);
        Sanctum::actingAs(marketplaceMappingApiBranchUser($foreignBranch->id));

        postJson("/api/marketplace/connections/{$foreignConnection->ulid}/product-mappings", [
            'product_id' => $legacyProduct->id,
            'external_product_id' => 'MP-FOREIGN-LEGACY',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('product_id')
            ->assertJsonPath('errors.product_id.0', __('marketplace.product_company_mismatch'));

        expect($company->id)->not->toBe($foreignCompany->id);
    });

    it('membatasi pemetaan pada cabang/perusahaan dan izin pengguna', function () {
        [$company, $ownBranch] = marketplaceMappingApiWorld();
        $foreignBranch = Branch::factory()->create(['company_id' => $company->id]);
        $foreignCompany = Company::factory()->create(['is_default' => false]);
        $foreignCompanyBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $ownConnection = marketplaceMappingApiConnection($ownBranch);
        $otherBranchConnection = marketplaceMappingApiConnection($foreignBranch);
        $otherCompanyConnection = marketplaceMappingApiConnection($foreignCompanyBranch);
        $product = marketplaceMappingApiProduct($ownBranch);
        $mapping = MarketplaceProductMapping::factory()->forConnection($otherBranchConnection)->create([
            'product_id' => $product->id,
        ]);
        $otherCompanyMapping = MarketplaceProductMapping::factory()->forConnection($otherCompanyConnection)->create();

        Sanctum::actingAs(marketplaceMappingApiBranchUser($ownBranch->id));

        getJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings")->assertOk();
        getJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/product-mappings")->assertNotFound();
        getJson("/api/marketplace/connections/{$otherCompanyConnection->ulid}/product-mappings")->assertForbidden();

        postJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-CABANG-LAIN',
        ])->assertNotFound();

        putJson("/api/marketplace/connections/{$otherBranchConnection->ulid}/product-mappings/{$mapping->ulid}", [
            'external_product_id' => 'MP-UBAH-LAIN',
        ])->assertNotFound();

        deleteJson("/api/marketplace/connections/{$otherCompanyConnection->ulid}/product-mappings/{$otherCompanyMapping->ulid}")
            ->assertForbidden();

        Sanctum::actingAs(marketplaceMappingApiViewUser());

        getJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings")->assertOk();
        postJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings", [
            'product_id' => $product->id,
            'external_product_id' => 'MP-LIHAT-SAJA',
        ])->assertForbidden();

        Sanctum::actingAs(createTestUserWithPermissions([]));

        getJson("/api/marketplace/connections/{$ownConnection->ulid}/product-mappings")->assertForbidden();
    });
});

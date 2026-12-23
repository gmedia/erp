<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use App\Models\Product;
use App\Models\ProductPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('product-prices');

const PPCS_PERMISSIONS = ['product_price', 'product_price.create', 'product_price.edit', 'product_price.delete'];

function ppcsProduct(Company $company): Product
{
    return Product::factory()->create(['company_id' => $company->id, 'branch_id' => null, 'selling_price' => '1000.00']);
}

function ppcsPrice(Product $product, ?Company $company, ?Branch $branch = null): ProductPrice
{
    return ProductPrice::factory()->create([
        'product_id' => $product->id,
        'company_id' => $company?->id,
        'branch_id' => $branch?->id,
        'customer_category_id' => null,
        'price' => '900.00',
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);
}

/**
 * @param  array<string, string>  $headers
 */
function ppcsListedIds(string $query = '', array $headers = []): Collection
{
    return collect(getJson('/api/product-prices?per_page=100' . $query, $headers)->assertOk()->json('data'))->pluck('id')->sort()->values();
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $this->productA = ppcsProduct($this->companyA);
    $this->productB = ppcsProduct($this->companyB);
    $this->priceA = ppcsPrice($this->productA, $this->companyA);
    $this->priceB = ppcsPrice($this->productB, $this->companyB);
});

test('daftar, pencarian, dan filter harga hanya memuat perusahaan aktif', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, PPCS_PERMISSIONS));

    expect(ppcsListedIds()->all())->toBe([$this->priceA->id])
        ->and(ppcsListedIds('&search=' . $this->productB->code))->toBeEmpty()
        ->and(ppcsListedIds('&id=' . $this->priceB->id))->toBeEmpty()
        ->and(ppcsListedIds('&product_id=' . $this->productB->id))->toBeEmpty();
});

test('pemegang view_all_companies melihat dan mengelola harga perusahaan yang dipilih saja', function () {
    $headers = ['X-Company-Id' => (string) $this->companyB->id];
    Sanctum::actingAs(createCompanyUser($this->companyA, [...PPCS_PERMISSIONS, 'view_all_companies']));

    expect(ppcsListedIds()->all())->toBe([$this->priceA->id])
        ->and(ppcsListedIds(headers: $headers)->all())->toBe([$this->priceB->id]);

    getJson("/api/product-prices/{$this->priceB->ulid}")->assertForbidden();
    putJson("/api/product-prices/{$this->priceB->ulid}", ['price' => '850.00'], $headers)->assertOk();
    getJson("/api/product-prices/{$this->priceA->ulid}", $headers)->assertForbidden();
    getJson("/api/product-prices/resolve?product_id={$this->productB->id}&transaction_date=2026-06-01", $headers)
        ->assertOk()->assertJsonPath('data.unit_price', '850.00');
});

test('harga tanpa perusahaan dianggap milik perusahaan default', function () {
    $legacy = ppcsPrice($this->productA, null);

    Sanctum::actingAs(createCompanyUser($this->companyA, PPCS_PERMISSIONS));
    expect(ppcsListedIds()->all())->toBe([$this->priceA->id, $legacy->id]);
    getJson("/api/product-prices/{$legacy->ulid}")->assertOk();

    Sanctum::actingAs(createCompanyUser($this->companyB, PPCS_PERMISSIONS));
    expect(ppcsListedIds()->all())->toBe([$this->priceB->id]);
    getJson("/api/product-prices/{$legacy->ulid}")->assertForbidden();
});

test('pengguna satu cabang tidak melihat harga global perusahaan lain', function () {
    $branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $ownBranchPrice = ppcsPrice($this->productA, $this->companyA, $branchA);
    ppcsPrice($this->productA, $this->companyA, Branch::factory()->create(['company_id' => $this->companyA->id]));
    $user = createTestUserWithPermissions(PPCS_PERMISSIONS);
    Employment::factory()->create(['employee_id' => $user->employee->id, 'branch_id' => $branchA->id]);
    Sanctum::actingAs($user);

    expect(ppcsListedIds()->all())->toBe([$this->priceA->id, $ownBranchPrice->id]);
    getJson("/api/product-prices/{$this->priceB->ulid}")->assertForbidden();
});

test('harga perusahaan lain tidak bisa dibaca, diubah, atau dihapus', function () {
    $before = $this->priceB->fresh()->getAttributes();
    $path = "/api/product-prices/{$this->priceB->ulid}";
    Sanctum::actingAs(createCompanyUser($this->companyA, PPCS_PERMISSIONS));

    foreach ([getJson($path), putJson($path, ['price' => '1.00']), putJson($path, ['price' => 'gratis']), deleteJson($path)] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->priceB->fresh()?->getAttributes())->toBe($before);
});

test('produk, cabang, dan perusahaan lain pada payload ditolak sebelum validasi', function () {
    $count = ProductPrice::query()->count();
    $before = $this->priceA->fresh()->getAttributes();
    $payload = ['product_id' => $this->productA->id, 'price' => '800.00', 'effective_from' => '2026-01-01'];
    Sanctum::actingAs(createCompanyUser($this->companyA, PPCS_PERMISSIONS));

    foreach ([['product_id' => $this->productB->id], ['branch_id' => $this->branchB->id], ['company_id' => $this->companyB->id]] as $foreign) {
        foreach ([
            postJson('/api/product-prices', [...$payload, ...$foreign]),
            postJson('/api/product-prices', $foreign),
            putJson("/api/product-prices/{$this->priceA->ulid}", $foreign),
        ] as $response) {
            $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        }
    }

    foreach (['product_id' => 999999, 'branch_id' => 999999] as $key => $missing) {
        postJson('/api/product-prices', [...$payload, $key => $missing])->assertUnprocessable()->assertJsonValidationErrors($key);
    }

    postJson('/api/product-prices', [...$payload, 'product_id' => '0' . $this->productB->id])->assertForbidden();

    expect(ProductPrice::query()->count())->toBe($count)
        ->and($this->priceA->fresh()->getAttributes())->toBe($before);
});

test('harga baru disimpan di perusahaan aktif', function () {
    $payload = ['product_id' => $this->productB->id, 'branch_id' => $this->branchB->id, 'price' => '800.00', 'effective_from' => '2026-01-01'];

    Sanctum::actingAs(createCompanyUser($this->companyB, PPCS_PERMISSIONS));
    $id = postJson('/api/product-prices', $payload)->assertCreated()->assertJsonPath('data.company_id', $this->companyB->id)->json('data.id');
    expect(ppcsListedIds()->all())->toBe([$this->priceB->id, $id]);

    Sanctum::actingAs(createCompanyUser($this->companyA, [...PPCS_PERMISSIONS, 'view_all_companies']));
    postJson('/api/product-prices', $payload, ['X-Company-Id' => (string) $this->companyB->id])
        ->assertCreated()->assertJsonPath('data.company_id', $this->companyB->id);
});

test('harga satuan produk atau cabang perusahaan lain tidak bisa ditanyakan', function () {
    $resolve = fn (array $query) => getJson('/api/product-prices/resolve?' . http_build_query(['transaction_date' => '2026-06-01', ...$query]));
    Sanctum::actingAs(createCompanyUser($this->companyA, ['product_price']));

    $resolve(['product_id' => $this->productB->id])
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    $resolve(['product_id' => $this->productA->id, 'branch_id' => $this->branchB->id])
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    $resolve(['product_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('product_id');
    $resolve(['product_id' => $this->productA->id])->assertOk()->assertJsonPath('data.product_price_id', $this->priceA->id);
});

test('filter cabang memuat harga cabang yang dipilih', function () {
    $branches = Branch::factory()->count(2)->create(['company_id' => $this->companyA->id]);
    $prices = $branches->map(fn (Branch $branch): ProductPrice => ppcsPrice($this->productA, $this->companyA, $branch));
    Sanctum::actingAs(createCompanyUser($this->companyA, PPCS_PERMISSIONS));

    foreach ($branches as $index => $branch) {
        expect(ppcsListedIds("&branch_id={$branch->id}")->all())->toBe([$prices[$index]->id]);
    }
});

test('migrasi mengembalikan harga lama ke perusahaan pemiliknya', function () {
    $sharedProduct = Product::factory()->create(['branch_id' => null]);
    Product::query()->whereKey($sharedProduct->id)->update(['company_id' => null]);
    $wrongCompany = ppcsPrice($this->productB, $this->companyA);
    $withoutCompany = ppcsPrice($this->productB, null);
    $sharedForBranch = ppcsPrice($sharedProduct, $this->companyA, $this->branchB);
    $sharedForAll = ppcsPrice($sharedProduct, $this->companyA);
    $migration = require database_path('migrations/2027_05_17_000100_backfill_company_id_on_product_prices.php');

    $migration->up();
    $migration->up();

    foreach ([$wrongCompany, $withoutCompany, $sharedForBranch, $this->priceB] as $price) {
        expect($price->fresh()->company_id)->toBe($this->companyB->id);
    }

    foreach ([$sharedForAll, $this->priceA] as $price) {
        expect($price->fresh()->company_id)->toBe($this->companyA->id);
    }
});

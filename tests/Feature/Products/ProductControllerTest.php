<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseOrderItem;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('products');

describe('Product API Endpoints', function () {
    beforeEach(function () {
        $user = createTestUserWithPermissions(['product', 'product.create', 'product.edit', 'product.delete']);
        Sanctum::actingAs($user, ['*']);
    });

    test('index returns paginated products with proper structure', function () {
        Product::factory()->count(15)->create();

        $response = getJson('/api/products?per_page=10');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id', 'code', 'name', 'type', 'category', 'unit', 'branch', 'cost', 'selling_price', 'status',
                    ],
                ],
                'meta' => ['total', 'per_page'],
            ]);

        expect($response->json('meta.total'))->toBe(15)
            ->and($response->json('data'))->toHaveCount(10);
    });

    test('index supports filtering by category', function () {
        $cat = ProductCategory::factory()->create();
        Product::factory()->create(['product_category_id' => $cat->id]);
        Product::factory()->create();

        $response = getJson("/api/products?product_category_id={$cat->id}");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.category.id'))->toBe($cat->id);
    });

    test('index supports filtering by branch', function () {
        $branch = Branch::factory()->create();
        Product::factory()->create(['branch_id' => $branch->id]);
        Product::factory()->create();

        $response = getJson("/api/products?branch_id={$branch->id}");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.branch.id'))->toBe($branch->id);
    });

    test('index supports filtering by type', function () {
        Product::factory()->create(['type' => 'finished_good']);
        Product::factory()->create(['type' => 'raw_material']);

        $response = getJson('/api/products?type=finished_good');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.type'))->toBe('finished_good');
    });

    test('index supports filtering by status', function () {
        Product::factory()->create(['status' => 'active']);
        Product::factory()->create(['status' => 'inactive']);

        $response = getJson('/api/products?status=active');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.status'))->toBe('active');
    });

    test('index supports search', function () {
        Product::factory()->create(['name' => 'Searchable Product']);
        Product::factory()->create(['name' => 'Other Product']);

        $response = getJson('/api/products?search=Searchable');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.name'))->toBe('Searchable Product');
    });

    test('index supports sorting by category name', function () {
        $categoryA = ProductCategory::factory()->create(['name' => 'AAA Category']);
        $categoryB = ProductCategory::factory()->create(['name' => 'BBB Category']);

        Product::factory()->create(['product_category_id' => $categoryB->id]);
        Product::factory()->create(['product_category_id' => $categoryA->id]);

        $response = getJson('/api/products?sort_by=category&sort_direction=asc&per_page=10');

        $response->assertOk();
        expect($response->json('data.0.category.name'))->toBe('AAA Category')
            ->and($response->json('data.1.category.name'))->toBe('BBB Category');
    });

    test('store creates product with valid data', function () {
        $cat = ProductCategory::factory()->create();
        $unit = Unit::factory()->create();

        $data = [
            'code' => 'TEST-001',
            'name' => 'Test Product',
            'type' => 'finished_good',
            'product_category_id' => $cat->id,
            'unit_id' => $unit->id,
            'cost' => '500.00',
            'selling_price' => '750.00',
            'status' => 'active',
            'billing_model' => 'one_time',
        ];

        $response = postJson('/api/products', $data);

        $response->assertCreated();
        assertDatabaseHas('products', [
            'code' => 'TEST-001',
            'name' => 'Test Product',
        ]);
    });

    test('store fails with invalid data', function () {
        $response = postJson('/api/products', [
            'name' => '',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'code', 'type', 'product_category_id', 'unit_id']);
    });

    test('show returns single product', function () {
        $product = Product::factory()->create();

        $response = getJson("/api/products/{$product->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $product->id);
    });

    test('update modifies product data', function () {
        $product = Product::factory()->create(['name' => 'Old Name']);

        $response = putJson("/api/products/{$product->id}", [
            'name' => 'New Name',
        ]);

        $response->assertOk();
        expect($product->fresh()->name)->toBe('New Name');
    });

    test('destroy removes product', function () {
        $product = Product::factory()->create();

        $response = deleteJson("/api/products/{$product->id}");

        $response->assertNoContent();
        assertDatabaseMissing('products', ['id' => $product->id]);
    });

    test('destroy returns 422 product.in_use when product is referenced by uncovered FK table', function () {
        $product = Product::factory()->create();
        PurchaseOrderItem::factory()->create(['product_id' => $product->id]);

        deleteJson("/api/products/{$product->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'product.in_use');

        expect($product->fresh())->not->toBeNull();
    });

    test('export returns download link', function () {
        Product::factory()->count(5)->create();

        $response = postJson('/api/products/export');

        $response->assertOk()
            ->assertJsonStructure(['url', 'filename']);
    });

    test('store rejects category and unit owned by another company but allows global and own', function () {
        $companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(createCompanyUser($companyA, ['product', 'product.create', 'product.edit']), ['*']);

        $foreignCategory = ProductCategory::factory()->create(['company_id' => $companyB->id]);
        $foreignUnit = Unit::factory()->create(['company_id' => $companyB->id]);
        $ownCategory = ProductCategory::factory()->create(['company_id' => $companyA->id]);
        $ownUnit = Unit::factory()->create(['company_id' => $companyA->id]);
        $globalCategory = ProductCategory::factory()->create(['company_id' => null]);
        $globalUnit = Unit::factory()->create(['company_id' => null]);

        $payload = static fn (ProductCategory $category, Unit $unit, string $code): array => [
            'code' => $code,
            'name' => 'Produk Uji',
            'type' => 'finished_good',
            'product_category_id' => $category->id,
            'unit_id' => $unit->id,
            'cost' => '100',
            'selling_price' => '150',
            'billing_model' => 'one_time',
            'status' => 'active',
        ];

        postJson('/api/products', $payload($foreignCategory, $ownUnit, 'PRD-FOREIGN-CAT'))
            ->assertUnprocessable()->assertJsonValidationErrors('product_category_id');
        postJson('/api/products', $payload($ownCategory, $foreignUnit, 'PRD-FOREIGN-UNIT'))
            ->assertUnprocessable()->assertJsonValidationErrors('unit_id');

        postJson('/api/products', [
            ...$payload($ownCategory, $ownUnit, 'PRD-FOREIGN-CONV'),
            'unit_conversions' => [['unit_id' => $foreignUnit->id, 'factor' => 12]],
        ])->assertUnprocessable()->assertJsonValidationErrors('unit_conversions.0.unit_id');

        postJson('/api/products', $payload($ownCategory, $ownUnit, 'PRD-OWN-OK'))->assertCreated();
        postJson('/api/products', $payload($globalCategory, $globalUnit, 'PRD-GLOBAL-OK'))->assertCreated();
    });
});

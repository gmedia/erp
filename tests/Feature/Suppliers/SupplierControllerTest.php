<?php

use App\Models\Branch;
use App\Models\PortalAccount;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('suppliers');

describe('Supplier API Endpoints', function () {
    beforeEach(function () {
        // Create user with all supplier permissions
        $user = createTestUserWithPermissions([
            'supplier',
            'supplier.create',
            'supplier.edit',
            'supplier.delete',
        ]);

        actingAs($user);
    });

    test('index returns paginated suppliers', function () {
        $baseline = Supplier::count();
        Supplier::factory()->count(15)->create();

        $response = getJson('/api/suppliers?per_page=10');

        $response->assertOk()
            ->assertJsonStructure([
                'data',
                'meta' => ['total', 'per_page', 'current_page'],
            ]);

        expect($response->json('meta.total'))->toBe($baseline + 15)
            ->and($response->json('data'))->toHaveCount(10);
    });

    test('index supports search filtering', function () {
        Supplier::factory()->create(['name' => 'Tech Corp', 'email' => 'tech@example.com']);
        Supplier::factory()->create(['name' => 'Furniture Mart', 'email' => 'furniture@example.com']);

        $response = getJson('/api/suppliers?search=Tech');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.name'))->toBe('Tech Corp');
    });

    test('index supports filtering by branch', function () {
        $branch1 = Branch::factory()->create(['name' => 'Branch A']);
        $branch2 = Branch::factory()->create(['name' => 'Branch B']);

        Supplier::factory()->create(['branch_id' => $branch1->id]);
        Supplier::factory()->create(['branch_id' => $branch2->id]);

        $response = getJson('/api/suppliers?branch_id=' . $branch1->id);

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.branch.id'))->toBe($branch1->id);
    });

    test('index supports filtering by category', function () {
        $category = SupplierCategory::factory()->create();
        Supplier::factory()->create(['category_id' => $category->id]);
        Supplier::factory()->create(); // different category

        $response = getJson('/api/suppliers?category_id=' . $category->id);

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.category.id'))->toBe($category->id);
    });

    test('index supports filtering by status', function () {
        // Get existing suppliers count before creating new ones
        $baselineActive = Supplier::where('status', 'active')->count();

        Supplier::factory()->create(['status' => 'active']);
        Supplier::factory()->create(['status' => 'inactive']);

        $response = getJson('/api/suppliers?status=active');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount($baselineActive + 1)
            ->and($response->json('data.0.status'))->toBe('active');
    });

    test('store creates supplier', function () {
        $branch = Branch::factory()->create();
        $category = SupplierCategory::factory()->create();
        $data = [
            'name' => 'New Supplier',
            'email' => 'new@example.com',
            'phone' => '1234567890',
            'address' => '123 St',
            'branch_id' => $branch->id,
            'category_id' => $category->id,
            'status' => 'active',
        ];

        $response = postJson('/api/suppliers', $data);

        $response->assertCreated()
            ->assertJsonFragment(['name' => 'New Supplier']);

        assertDatabaseHas('suppliers', ['email' => 'new@example.com']);
    });

    test('store validates unique email', function () {
        Supplier::factory()->create(['email' => 'existing@example.com']);
        $branch = Branch::factory()->create();
        $category = SupplierCategory::factory()->create();

        $response = postJson('/api/suppliers', [
            'name' => 'Another Supplier',
            'email' => 'existing@example.com',
            'branch_id' => $branch->id,
            'category_id' => $category->id,
            'status' => 'active',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    });

    test('update modifies supplier', function () {
        $supplier = Supplier::factory()->create();
        $category = SupplierCategory::factory()->create();
        $data = [
            'name' => 'Updated Supplier',
            'email' => $supplier->email, // keep same email
            'category_id' => $category->id,
            'status' => 'inactive',
        ];

        $response = putJson("/api/suppliers/{$supplier->id}", $data);

        $response->assertOk()
            ->assertJsonFragment(['name' => 'Updated Supplier']);

        $supplier->refresh();
        expect($supplier->name)->toBe('Updated Supplier')
            ->and($supplier->status)->toBe('inactive');
    });

    test('show returns supplier detail with branch and category loaded', function () {
        $branch = Branch::factory()->create();
        $category = SupplierCategory::factory()->create();
        $supplier = Supplier::factory()->create([
            'branch_id' => $branch->id,
            'category_id' => $category->id,
            'name' => 'Detailed Supplier',
        ]);

        $response = getJson("/api/suppliers/{$supplier->id}");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'name',
                    'branch' => ['id', 'name'],
                    'category' => ['id', 'name'],
                ],
            ])
            ->assertJsonPath('data.id', $supplier->id)
            ->assertJsonPath('data.name', 'Detailed Supplier')
            ->assertJsonPath('data.branch.id', $branch->id)
            ->assertJsonPath('data.category.id', $category->id);
    });

    test('show returns 404 for non-existent supplier', function () {
        getJson('/api/suppliers/999999')
            ->assertStatus(404);
    });

    test('destroy removes supplier', function () {
        $supplier = Supplier::factory()->create();

        $response = deleteJson("/api/suppliers/{$supplier->id}");

        $response->assertNoContent();
        assertDatabaseMissing('suppliers', ['id' => $supplier->id]);
    });

    test('destroy returns 422 supplier.in_use when supplier has uncovered transaction documents', function (string $modelClass, array $attributes) {
        $supplier = Supplier::factory()->create();
        $modelClass::factory()->create(['supplier_id' => $supplier->id, ...$attributes]);

        deleteJson("/api/suppliers/{$supplier->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'supplier.in_use');

        expect($supplier->fresh())->not->toBeNull();
    })->with([
        'supplier bill' => [SupplierBill::class, ['status' => 'draft']],
        'purchase order' => [PurchaseOrder::class, []],
    ]);

    test('destroy keeps returning 422 supplier.has_portal_accounts when supplier has portal account', function () {
        $supplier = Supplier::factory()->create();
        PortalAccount::query()->create([
            'company_id' => $supplier->company_id,
            'portal_type' => PortalAccount::TYPE_SUPPLIER,
            'supplier_id' => $supplier->id,
            'name' => 'Budi Santoso',
            'email' => 'budi.supplier.portal.' . $supplier->id . '@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);

        deleteJson("/api/suppliers/{$supplier->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'supplier.has_portal_accounts');

        expect($supplier->fresh())->not->toBeNull();
    });
});

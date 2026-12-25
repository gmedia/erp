<?php

use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerDownPayment;
use App\Models\CustomerInvoice;
use App\Models\PortalAccount;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('customers');

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function customerPayload(array $overrides = []): array
{
    return [
        'name' => 'PT Sinar Mandiri',
        'email' => 'keuangan@sinarmandiri.example.com',
        'address' => 'Jl. Jenderal Sudirman No. 45',
        'branch_id' => Branch::factory()->create()->id,
        'category_id' => CustomerCategory::factory()->create()->id,
        'status' => 'active',
        ...$overrides,
    ];
}

describe('Customer API Endpoints', function () {
    beforeEach(function () {
        // Create user with all customer permissions for existing tests
        $user = createTestUserWithPermissions(['customer', 'customer.create', 'customer.edit', 'customer.delete']);
        Sanctum::actingAs($user, ['*']);
    });

    test('index returns paginated customers with proper meta structure', function () {
        Customer::factory()->count(25)->create();

        $response = getJson('/api/customers?per_page=10');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'email',
                        'phone',
                        'address',
                        'branch' => ['id', 'name'],
                        'category' => ['id', 'name'],
                        'status',
                        'notes',
                        'created_at',
                        'updated_at',
                    ],
                ],
                'meta' => [
                    'current_page',
                    'from',
                    'last_page',
                    'per_page',
                    'to',
                    'total',
                ],
            ]);

        expect($response->json('meta.total'))->toBe(25)
            ->and($response->json('meta.per_page'))->toBe(10)
            ->and($response->json('data'))->toHaveCount(10);
    });

    test('index supports search filtering by multiple fields', function () {
        Customer::factory()->create(['name' => 'John Smith', 'email' => 'john@example.com']);
        Customer::factory()->create(['name' => 'Jane Doe', 'email' => 'jane@example.com']);
        Customer::factory()->create(['name' => 'Bob Johnson', 'email' => 'bob@example.com']);

        $response = getJson('/api/customers?search=john');

        $response->assertOk();

        $data = $response->json('data');
        expect($data)->toHaveCount(2); // John Smith and Bob Johnson (john in email)
    });

    test('index filters by branch', function () {
        Customer::query()->delete();
        $branchA = Branch::factory()->create(['name' => 'Branch A']);
        $branchB = Branch::factory()->create(['name' => 'Branch B']);

        Customer::factory()->count(2)->create(['branch_id' => $branchA->id]);
        Customer::factory()->create(['branch_id' => $branchB->id]);

        $response = getJson('/api/customers?branch_id=' . $branchA->id);

        $response->assertOk();

        $data = $response->json('data');
        expect($data)->toHaveCount(2);
        foreach ($data as $customer) {
            expect($customer['branch']['id'])->toBe($branchA->id);
        }
    });

    test('index filters by category', function () {
        Customer::query()->delete();
        $categoryA = CustomerCategory::factory()->create(['name' => 'Category A']);
        $categoryB = CustomerCategory::factory()->create(['name' => 'Category B']);

        Customer::factory()->count(2)->create(['category_id' => $categoryA->id]);
        Customer::factory()->create(['category_id' => $categoryB->id]);

        $response = getJson('/api/customers?category_id=' . $categoryA->id);

        $response->assertOk();

        $data = $response->json('data');
        expect($data)->toHaveCount(2);
        foreach ($data as $customer) {
            expect($customer['category']['id'])->toBe($categoryA->id);
        }
    });

    test('index supports filtering by status', function () {
        Customer::factory()->create(['status' => 'active']);
        Customer::factory()->create(['status' => 'inactive']);
        Customer::factory()->create(['status' => 'active']);

        $response = getJson('/api/customers?status=active');

        $response->assertOk();

        $data = $response->json('data');
        expect($data)->toHaveCount(2);
        foreach ($data as $customer) {
            expect($customer['status'])->toBe('active');
        }
    });

    test('index supports sorting by different fields', function () {
        Customer::factory()->create(['name' => 'Z Customer']);
        Customer::factory()->create(['name' => 'A Customer']);

        $response = getJson('/api/customers?sort_by=name&sort_direction=asc');

        $response->assertOk();

        $data = $response->json('data');
        $names = array_column($data, 'name');
        $aIndex = array_search('A Customer', $names);
        $zIndex = array_search('Z Customer', $names);
        expect($aIndex)->toBeLessThan($zIndex);
    });

    test('export returns download url and filename', function () {
        Customer::factory()->count(5)->create();

        $response = postJson('/api/customers/export');

        $response->assertOk()
            ->assertJsonStructure(['url', 'filename']);

        $filename = $response->json('filename');
        expect($filename)->toContain('customers_export_');
    });

    test('store creates customer with valid data and returns 201 status', function () {
        $branch = Branch::factory()->create();
        $category = CustomerCategory::factory()->create();

        $customerData = [
            'name' => 'John Doe',
            'email' => 'john.doe@example.com',
            'phone' => '555-1234-5678',
            'address' => '123 Main Street, City, Country',
            'branch_id' => $branch->id,
            'category_id' => $category->id,
            'status' => 'active',
            'notes' => 'VIP customer',
        ];

        $response = postJson('/api/customers', $customerData);

        $response->assertCreated()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'name',
                    'email',
                    'phone',
                    'address',
                    'branch',
                    'category',
                    'status',
                    'notes',
                    'created_at',
                    'updated_at',
                ],
            ])
            ->assertJsonFragment([
                'name' => 'John Doe',
                'email' => 'john.doe@example.com',
                'status' => 'active',
            ]);

        expect($response->json('data.category.id'))->toBe($category->id);

        assertDatabaseHas('customers', [
            'email' => 'john.doe@example.com',
            'name' => 'John Doe',
        ]);
    });

    test('store validates required fields', function () {
        $response = postJson('/api/customers', []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'name',
                'email',
                'address',
                'branch_id',
                'category_id',
                'status',
            ]);
    });

    test('store and update reject a blank address', function (?string $address) {
        $customer = Customer::factory()->create(['address' => 'Jl. Diponegoro No. 7']);

        postJson('/api/customers', customerPayload(['address' => $address]))
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['address']);
        putJson("/api/customers/{$customer->ulid}", ['address' => $address])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['address']);

        expect($customer->refresh()->address)->toBe('Jl. Diponegoro No. 7')
            ->and(Customer::query()->count())->toBe(1);
    })->with([
        'null' => [null],
        'empty string' => [''],
    ]);

    test('store without an address is rejected instead of failing on the database', function () {
        postJson('/api/customers', Arr::except(customerPayload(), 'address'))
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['address']);
    });

    test('update without an address keeps the stored one', function () {
        $customer = Customer::factory()->create(['address' => 'Jl. Diponegoro No. 7']);

        putJson("/api/customers/{$customer->ulid}", ['name' => 'Nama Baru'])
            ->assertOk()
            ->assertJsonPath('data.address', 'Jl. Diponegoro No. 7');

        expect($customer->refresh()->address)->toBe('Jl. Diponegoro No. 7');
    });

    test('store validates unique email constraint', function () {
        Customer::factory()->create(['email' => 'existing@example.com']);
        $branch = Branch::factory()->create();

        $category = CustomerCategory::factory()->create();

        $response = postJson('/api/customers', [
            'name' => 'New Customer',
            'email' => 'existing@example.com',
            'address' => '123 Test Street',
            'branch_id' => $branch->id,
            'category_id' => $category->id,
            'status' => 'active',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    });

    test('show returns single customer with full resource structure', function () {
        $customer = Customer::factory()->create();

        $response = getJson("/api/customers/{$customer->id}");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'name',
                    'email',
                    'phone',
                    'address',
                    'branch',
                    'category',
                    'status',
                    'notes',
                    'created_at',
                    'updated_at',
                ],
            ])
            ->assertJsonFragment([
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email,
            ]);
    });

    test('show returns 404 for non-existent customer', function () {
        $response = getJson('/api/customers/99999');

        $response->assertNotFound();
    });

    test('update modifies customer and returns updated resource', function () {
        $branch = Branch::factory()->create();
        $customer = Customer::factory()->create([
            'name' => 'Old Name',
            'branch_id' => $branch->id,
        ]);

        $newBranch = Branch::factory()->create();
        $newCategory = CustomerCategory::factory()->create();

        $updateData = [
            'name' => 'Updated Name',
            'email' => $customer->email,
            'address' => $customer->address,
            'branch_id' => $newBranch->id,
            'category_id' => $newCategory->id,
            'status' => 'active',
        ];

        $response = putJson("/api/customers/{$customer->id}", $updateData);

        $response->assertOk()
            ->assertJsonFragment([
                'name' => 'Updated Name',
            ]);

        expect($response->json('data.category.id'))->toBe($newCategory->id);

        $customer->refresh();
        expect($customer->name)->toBe('Updated Name')
            ->and($customer->branch_id)->toBe($newBranch->id)
            ->and($customer->category_id)->toBe($newCategory->id);
    });

    test('update validates fields when provided with invalid data', function () {
        $customer = Customer::factory()->create();

        $response = putJson("/api/customers/{$customer->id}", [
            'name' => '', // Empty name
            'email' => 'invalid-email', // Invalid email format
            'branch_id' => 'invalid-branch', // Invalid branch
            'category_id' => 'invalid-category', // Invalid category
            'status' => 'invalid-status', // Invalid status
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'name',
                'email',
                'branch_id',
                'category_id',
                'status',
            ]);
    });

    test('update ignores unique email validation for same customer', function () {
        $branch = Branch::factory()->create();
        $category = CustomerCategory::factory()->create();
        $customer = Customer::factory()->create(['email' => 'john@example.com']);

        $response = putJson("/api/customers/{$customer->id}", [
            'name' => 'Updated Name',
            'email' => 'john@example.com', // Same email should be allowed
            'address' => '123 Test Street',
            'branch_id' => $branch->id,
            'category_id' => $category->id,
            'status' => 'active',
        ]);

        $response->assertOk();
    });

    test('update returns 404 for non-existent customer', function () {
        $branch = Branch::factory()->create();
        $category = CustomerCategory::factory()->create();

        $response = putJson('/api/customers/99999', [
            'name' => 'Test Customer',
            'email' => 'test@example.com',
            'address' => '123 Test Street',
            'branch_id' => $branch->id,
            'category_id' => $category->id,
            'status' => 'active',
        ]);

        $response->assertNotFound();
    });

    test('store saves the credit limit and returns it', function () {
        $response = postJson('/api/customers', customerPayload(['credit_limit' => '50000000.50']));

        $response->assertCreated()->assertJsonPath('data.credit_limit', '50000000.50');

        assertDatabaseHas('customers', ['id' => $response->json('data.id'), 'credit_limit' => '50000000.50']);
    });

    test('store without a credit limit means no limit', function (array $overrides) {
        $response = postJson('/api/customers', customerPayload($overrides));

        $response->assertCreated()->assertJsonPath('data.credit_limit', '0.00');

        assertDatabaseHas('customers', ['id' => $response->json('data.id'), 'credit_limit' => '0.00']);
    })->with([
        'omitted' => [[]],
        'null' => [['credit_limit' => null]],
        'blank' => [['credit_limit' => '']],
    ]);

    test('update changes the credit limit', function (mixed $sent, string $stored) {
        $customer = Customer::factory()->create(['credit_limit' => '1000000.00']);

        putJson("/api/customers/{$customer->ulid}", ['credit_limit' => $sent])
            ->assertOk()
            ->assertJsonPath('data.credit_limit', $stored);

        expect($customer->refresh()->credit_limit)->toBe($stored);
    })->with([
        'decimal string' => ['2500000.75', '2500000.75'],
        'json number' => [2500000.5, '2500000.50'],
        'column maximum' => ['9999999999999.99', '9999999999999.99'],
        'zero' => [0, '0.00'],
        'cleared' => [null, '0.00'],
    ]);

    test('update without a credit limit keeps the stored one', function () {
        $customer = Customer::factory()->create(['credit_limit' => '1000000.00']);

        putJson("/api/customers/{$customer->ulid}", ['name' => 'Nama Baru'])
            ->assertOk()
            ->assertJsonPath('data.credit_limit', '1000000.00');

        expect($customer->refresh()->credit_limit)->toBe('1000000.00');
    });

    test('store and update reject an invalid credit limit', function (mixed $creditLimit) {
        $customer = Customer::factory()->create(['credit_limit' => '1000000.00']);

        postJson('/api/customers', customerPayload(['credit_limit' => $creditLimit]))
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['credit_limit']);
        putJson("/api/customers/{$customer->ulid}", ['credit_limit' => $creditLimit])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['credit_limit']);

        expect($customer->refresh()->credit_limit)->toBe('1000000.00')
            ->and(Customer::query()->count())->toBe(1);
    })->with([
        'negative' => [-1],
        'text' => ['lima juta'],
        'thousands separators' => ['50.000.000'],
        'more than two decimals' => ['1000.555'],
        'larger than the column' => ['10000000000000'],
        'array' => [['1000']],
    ]);

    test('index and show return the credit limit', function () {
        $customer = Customer::factory()->create(['credit_limit' => '7500000.25']);

        getJson('/api/customers')->assertOk()->assertJsonPath('data.0.credit_limit', '7500000.25');
        getJson("/api/customers/{$customer->ulid}")->assertOk()->assertJsonPath('data.credit_limit', '7500000.25');
    });

    test('destroy removes customer and returns 204 status', function () {
        $customer = Customer::factory()->create();

        $response = deleteJson("/api/customers/{$customer->id}");

        $response->assertNoContent();

        assertDatabaseMissing('customers', ['id' => $customer->id]);
    });

    test('destroy returns 404 for non-existent customer', function () {
        $response = deleteJson('/api/customers/99999');

        $response->assertNotFound();
    });

    test('destroy returns 422 customer.in_use when customer has an AR receipt and keeps the customer', function () {
        $customer = Customer::factory()->create();
        ArReceipt::factory()->create(['customer_id' => $customer->id, 'status' => 'draft']);

        deleteJson("/api/customers/{$customer->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'customer.in_use');

        expect($customer->fresh())->not->toBeNull();
    });

    test('destroy returns 422 customer.in_use when customer has an invoice and keeps the customer', function () {
        $customer = Customer::factory()->create();
        CustomerInvoice::factory()->create(['customer_id' => $customer->id, 'status' => 'draft']);

        deleteJson("/api/customers/{$customer->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'customer.in_use');

        expect($customer->fresh())->not->toBeNull();
    });

    test('destroy returns 422 customer.in_use when customer has a down payment and keeps the customer', function () {
        $customer = Customer::factory()->create();
        CustomerDownPayment::factory()->create(['customer_id' => $customer->id]);

        deleteJson("/api/customers/{$customer->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'customer.in_use');

        expect($customer->fresh())->not->toBeNull();
    });

    test('destroy returns 422 customer.in_use when customer has another pre-checked transaction document', function (string $modelClass) {
        $customer = Customer::factory()->create();
        $modelClass::factory()->create(['customer_id' => $customer->id]);

        deleteJson("/api/customers/{$customer->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'customer.in_use');

        expect($customer->fresh())->not->toBeNull();
    })->with([
        'sales order' => [SalesOrder::class],
        'credit note' => [CreditNote::class],
    ]);

    test('destroy returns 422 customer.in_use via FK fallback for uncovered restricted references', function () {
        $customer = Customer::factory()->create();
        SalesQuotation::factory()->create(['customer_id' => $customer->id]);

        deleteJson("/api/customers/{$customer->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'customer.in_use');

        expect($customer->fresh())->not->toBeNull();
    });

    test('destroy keeps returning 422 customer.has_portal_accounts when customer has portal account', function () {
        $customer = Customer::factory()->create();
        PortalAccount::query()->create([
            'company_id' => $customer->company_id,
            'portal_type' => PortalAccount::TYPE_CUSTOMER,
            'customer_id' => $customer->id,
            'name' => 'Budi Santoso',
            'email' => 'budi.portal.' . $customer->id . '@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);

        deleteJson("/api/customers/{$customer->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'customer.has_portal_accounts');

        expect($customer->fresh())->not->toBeNull();
    });
});

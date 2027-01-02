<?php

use App\Models\ApiKey;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\IdempotencyKey;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Support\ApiKeys\FieldAllowlistFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('external-v1-writes');

/**
 * @return array{company: Company, branch: Branch}
 */
function extWriteTenant(): array
{
    $company = Company::factory()->create(['is_active' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return ['company' => $company, 'branch' => $branch];
}

/**
 * @param  list<string>  $scopes
 * @return array{0: ApiKey, 1: array<string, string>}
 */
function extWriteKey(Company $company, array $scopes, ?Branch $branch = null): array
{
    [$apiKey, $plain] = ApiKey::factory()->createWithPlain([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'scopes' => $scopes,
        'allowed_fields' => FieldAllowlistFilter::normalizeForScopes($scopes, []),
    ]);

    return [$apiKey, ['Authorization' => 'Bearer ' . $plain]];
}

function extWriteCategory(Company $company, string $code): ProductCategory
{
    return ProductCategory::factory()->create([
        'code' => $code,
        'company_id' => $company->id,
    ]);
}

function extWriteUnit(Company $company, string $code): Unit
{
    return Unit::factory()->create([
        'code' => $code,
        'company_id' => $company->id,
    ]);
}

function extWriteCustomer(Company $company, Branch $branch, string $code): Customer
{
    return Customer::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'code' => $code,
    ]);
}

it('menolak kunci baca-saja 403 pada semua endpoint tulis', function () {
    $t = extWriteTenant();
    [, $headers] = extWriteKey($t['company'], ['products:read', 'sales_orders:read']);

    postJson('/api/external/v1/products', ['code' => 'RO-1', 'name' => 'Read Only'], [...$headers, 'Idempotency-Key' => 'readonly-1'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'api_key.insufficient_scope');

    patchJson('/api/external/v1/products/ANY-CODE', ['name' => 'Read Only'], $headers)
        ->assertForbidden()
        ->assertJsonPath('error_code', 'api_key.insufficient_scope');

    postJson('/api/external/v1/sales-orders', [], [...$headers, 'Idempotency-Key' => 'readonly-2'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'api_key.insufficient_scope');
});

it('membuat dan memperbarui produk terlingkup perusahaan dengan kode kategori/satuan', function () {
    $t = extWriteTenant();
    $foreign = extWriteTenant();
    [, $headers] = extWriteKey($t['company'], ['products:write']);

    $category = extWriteCategory($t['company'], 'CAT-001');
    $unit = extWriteUnit($t['company'], 'PCS');

    $created = postJson('/api/external/v1/products', [
        'code' => 'EXT-SKU-001',
        'name' => 'Widget Eksternal',
        'description' => 'Deskripsi',
        'type' => 'finished_good',
        'category_code' => 'CAT-001',
        'unit_code' => 'PCS',
        'cost' => '10000.00',
        'selling_price' => '12500.50',
        'billing_model' => 'one_time',
        'status' => 'active',
    ], [...$headers, 'Idempotency-Key' => 'prod-create-001'])->assertCreated();

    expect($created->json('data.code'))->toBe('EXT-SKU-001')
        ->and($created->json('data.name'))->toBe('Widget Eksternal')
        ->and($created->json('data.selling_price'))->toBe('12500.50')
        ->and($created->json('data.is_active'))->toBeTrue()
        ->and($created->json('data'))->not->toHaveKeys(['company_id', 'branch_id', 'description', 'notes']);

    $product = Product::query()->where('code', 'EXT-SKU-001')->sole();

    expect($product->company_id)->toBe($t['company']->id)
        ->and($product->product_category_id)->toBe($category->id)
        ->and($product->unit_id)->toBe($unit->id);

    $updated = patchJson('/api/external/v1/products/EXT-SKU-001', [
        'name' => 'Widget Diperbarui',
        'description' => 'Deskripsi baru',
        'selling_price' => '15000.00',
        'is_active' => false,
    ], [...$headers, 'Idempotency-Key' => 'prod-update-001'])->assertOk();

    expect($updated->json('data.name'))->toBe('Widget Diperbarui')
        ->and($updated->json('data.selling_price'))->toBe('15000.00')
        ->and($updated->json('data.is_active'))->toBeFalse();

    expect($product->refresh()->status)->toBe('inactive')
        ->and($product->description)->toBe('Deskripsi baru')
        ->and($product->selling_price)->toBe('15000.00');

    patchJson('/api/external/v1/products/EXT-SKU-001', ['cost' => '1.00'], $headers)->assertStatus(422);

    Product::factory()->create([
        'code' => 'EXT-SKU-FOREIGN',
        'company_id' => $foreign['company']->id,
        'branch_id' => $foreign['branch']->id,
    ]);

    patchJson('/api/external/v1/products/EXT-SKU-FOREIGN', ['name' => 'Hack'], [...$headers, 'Idempotency-Key' => 'prod-update-foreign'])
        ->assertNotFound();

    postJson('/api/external/v1/products', [
        'code' => 'EXT-SKU-002',
        'name' => 'Lain',
        'company_id' => $foreign['company']->id,
        'product_category_id' => $category->id,
        'unit_id' => $unit->id,
    ], [...$headers, 'Idempotency-Key' => 'prod-create-002'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    extWriteCategory($foreign['company'], 'CAT-FOREIGN');
    extWriteUnit($foreign['company'], 'UNIT-FOREIGN');

    postJson('/api/external/v1/products', [
        'code' => 'EXT-SKU-003',
        'name' => 'Kategori Asing',
        'category_code' => 'CAT-FOREIGN',
        'unit_code' => 'PCS',
    ], [...$headers, 'Idempotency-Key' => 'prod-create-003'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/external/v1/products', [
        'code' => 'EXT-SKU-004',
        'name' => 'Satuan Asing',
        'category_code' => 'CAT-001',
        'unit_code' => 'UNIT-FOREIGN',
    ], [...$headers, 'Idempotency-Key' => 'prod-create-004'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});

it('membuat sales order draft dengan kalkulasi BCMath tanpa posting jurnal/stok', function () {
    $t = extWriteTenant();
    $foreign = extWriteTenant();
    [, $headers] = extWriteKey($t['company'], ['sales_orders:write'], $t['branch']);

    $category = extWriteCategory($t['company'], 'CAT-SO');
    $unit = extWriteUnit($t['company'], 'PCS');

    Product::factory()->create([
        'code' => 'SO-SKU-A',
        'name' => 'Produk A',
        'company_id' => $t['company']->id,
        'branch_id' => $t['branch']->id,
        'product_category_id' => $category->id,
        'unit_id' => $unit->id,
        'type' => 'finished_good',
        'selling_price' => '100000.00',
        'status' => 'active',
    ]);
    Product::factory()->create([
        'code' => 'SO-SKU-B',
        'name' => 'Produk B',
        'company_id' => $t['company']->id,
        'branch_id' => null,
        'product_category_id' => $category->id,
        'unit_id' => $unit->id,
        'type' => 'service',
        'selling_price' => '33333.33',
        'status' => 'active',
    ]);

    $customer = extWriteCustomer($t['company'], $t['branch'], 'CUST-SO-001');

    $response = postJson('/api/external/v1/sales-orders', [
        'customer_ulid' => $customer->ulid,
        'order_date' => '2027-01-15',
        'expected_delivery_date' => '2027-01-22',
        'items' => [
            ['product_code' => 'SO-SKU-A', 'quantity' => '2.5', 'unit_price' => '100000.00', 'discount_percent' => '10.00'],
            ['product_code' => 'SO-SKU-B', 'quantity' => '3', 'unit_price' => '33333.33'],
        ],
    ], [...$headers, 'Idempotency-Key' => 'so-create-001'])->assertCreated();

    $data = $response->json('data');

    expect($data['status'])->toBe('draft')
        ->and($data['ulid'])->toHaveLength(26)
        ->and($data['order_number'])->toStartWith('SO-')
        ->and($data['subtotal'])->toBe('349999.99')
        ->and($data['tax_amount'])->toBe('0.00')
        ->and($data['total_amount'])->toBe('324999.99');

    $order = SalesOrder::query()->where('ulid', $data['ulid'])->sole();

    expect($order->status)->toBe('draft')
        ->and($order->company_id)->toBe($t['company']->id)
        ->and($order->branch_id)->toBe($t['branch']->id)
        ->and($order->discount_amount)->toBe('25000.00')
        ->and($order->grand_total)->toBe('324999.99')
        ->and($order->confirmed_at)->toBeNull()
        ->and($order->items)->toHaveCount(2)
        ->and($order->items[0]->line_total)->toBe('225000.00')
        ->and($order->items[1]->line_total)->toBe('99999.99');

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);

    extWriteCustomer($t['company'], $t['branch'], 'CUST-SO-002');

    postJson('/api/external/v1/sales-orders', [
        'customer_code' => 'CUST-SO-002',
        'items' => [['product_code' => 'SO-SKU-B', 'quantity' => '1', 'unit_price' => '1000.00']],
    ], [...$headers, 'Idempotency-Key' => 'so-create-002'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft');

    $otherBranch = Branch::factory()->create(['company_id' => $t['company']->id]);

    postJson('/api/external/v1/sales-orders', [
        'branch_id' => $otherBranch->id,
        'customer_ulid' => $customer->ulid,
        'items' => [['product_code' => 'SO-SKU-A', 'quantity' => '1']],
    ], [...$headers, 'Idempotency-Key' => 'so-create-003'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'external_api.branch_forbidden');

    $foreignCustomer = extWriteCustomer($foreign['company'], $foreign['branch'], 'CUST-FOREIGN');

    postJson('/api/external/v1/sales-orders', [
        'customer_ulid' => $foreignCustomer->ulid,
        'items' => [['product_code' => 'SO-SKU-A', 'quantity' => '1']],
    ], [...$headers, 'Idempotency-Key' => 'so-create-004'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    Product::factory()->create([
        'code' => 'SO-SKU-FOREIGN',
        'company_id' => $foreign['company']->id,
        'branch_id' => null,
    ]);

    postJson('/api/external/v1/sales-orders', [
        'customer_ulid' => $customer->ulid,
        'items' => [['product_code' => 'SO-SKU-FOREIGN', 'quantity' => '1']],
    ], [...$headers, 'Idempotency-Key' => 'so-create-005'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/external/v1/sales-orders', [
        'customer_ulid' => '01J2X3Y4Z5A6B7C8D9E0F1G2H9',
        'items' => [['product_code' => 'SO-SKU-A', 'quantity' => '1']],
    ], [...$headers, 'Idempotency-Key' => 'so-create-006'])
        ->assertNotFound()
        ->assertJsonPath('error_code', 'external_api.reference_not_found');

    postJson('/api/external/v1/sales-orders', [
        'customer_ulid' => $customer->ulid,
        'items' => [['product_code' => 'NO-SUCH-SKU', 'quantity' => '1']],
    ], [...$headers, 'Idempotency-Key' => 'so-create-007'])
        ->assertNotFound()
        ->assertJsonPath('error_code', 'external_api.reference_not_found');
});

it('menegakkan Idempotency-Key: wajib, validasi, replay, konflik 409, dan isolasi antar API key', function () {
    $t = extWriteTenant();
    [, $headers] = extWriteKey($t['company'], ['products:write']);

    extWriteCategory($t['company'], 'CAT-IDEM');
    extWriteUnit($t['company'], 'PCS');

    $payload = [
        'code' => 'IDEM-SKU-001',
        'name' => 'Produk Idem',
        'category_code' => 'CAT-IDEM',
        'unit_code' => 'PCS',
    ];

    postJson('/api/external/v1/products', $payload, $headers)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'idempotency.key_required');

    postJson('/api/external/v1/products', $payload, [...$headers, 'Idempotency-Key' => ''])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'idempotency.key_invalid');

    postJson('/api/external/v1/products', $payload, [...$headers, 'Idempotency-Key' => str_repeat('a', 129)])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'idempotency.key_invalid');

    expect(Product::query()->where('code', 'IDEM-SKU-001')->exists())->toBeFalse();

    $first = postJson('/api/external/v1/products', $payload, [...$headers, 'Idempotency-Key' => 'idem-key-001'])->assertCreated();

    expect($first->headers->get('Idempotent-Replayed'))->toBe('false');

    $replay = postJson('/api/external/v1/products', $payload, [...$headers, 'Idempotency-Key' => 'idem-key-001'])->assertCreated();

    expect($replay->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($replay->json())->toBe($first->json())
        ->and(Product::query()->where('code', 'IDEM-SKU-001')->count())->toBe(1)
        ->and(IdempotencyKey::query()->count())->toBe(1);

    postJson('/api/external/v1/products', [
        'code' => 'IDEM-SKU-002',
        'name' => 'Beda',
        'category_code' => 'CAT-IDEM',
        'unit_code' => 'PCS',
    ], [...$headers, 'Idempotency-Key' => 'idem-key-001'])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'idempotency.key_reused');

    [, $otherHeaders] = extWriteKey($t['company'], ['products:write']);

    $other = postJson('/api/external/v1/products', [
        'code' => 'IDEM-SKU-003',
        'name' => 'Produk Lain',
        'category_code' => 'CAT-IDEM',
        'unit_code' => 'PCS',
    ], [...$otherHeaders, 'Idempotency-Key' => 'idem-key-001'])->assertCreated();

    expect($other->headers->get('Idempotent-Replayed'))->toBe('false')
        ->and(Product::query()->whereIn('code', ['IDEM-SKU-001', 'IDEM-SKU-003'])->count())->toBe(2);

    $patchPayload = ['name' => 'Produk Idem Diperbarui'];
    $patchFirst = patchJson('/api/external/v1/products/IDEM-SKU-001', $patchPayload, [...$headers, 'Idempotency-Key' => 'idem-patch-001'])->assertOk();
    $patchReplay = patchJson('/api/external/v1/products/IDEM-SKU-001', $patchPayload, [...$headers, 'Idempotency-Key' => 'idem-patch-001'])->assertOk();

    expect($patchFirst->headers->get('Idempotent-Replayed'))->toBe('false')
        ->and($patchReplay->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($patchReplay->json())->toBe($patchFirst->json());

    patchJson('/api/external/v1/products/IDEM-SKU-003', ['name' => 'Tanpa Key'], $otherHeaders)->assertOk();
});

it('menolak customer_code ambigu dalam satu perusahaan', function () {
    $t = extWriteTenant();
    $foreign = extWriteTenant();
    [, $headers] = extWriteKey($t['company'], ['sales_orders:write'], $t['branch']);

    $category = extWriteCategory($t['company'], 'CAT-AMB');
    $unit = extWriteUnit($t['company'], 'PCS');
    Product::factory()->create([
        'code' => 'SO-SKU-AMB',
        'name' => 'Produk Ambigu',
        'company_id' => $t['company']->id,
        'branch_id' => $t['branch']->id,
        'product_category_id' => $category->id,
        'unit_id' => $unit->id,
        'type' => 'finished_good',
        'selling_price' => '100000.00',
        'status' => 'active',
    ]);

    extWriteCustomer($t['company'], $t['branch'], 'CUST-AMB');
    extWriteCustomer($t['company'], $t['branch'], 'CUST-AMB');

    postJson('/api/external/v1/sales-orders', [
        'customer_code' => 'CUST-AMB',
        'items' => [['product_code' => 'SO-SKU-AMB', 'quantity' => '1']],
    ], [...$headers, 'Idempotency-Key' => 'so-amb-001'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'external_api.ambiguous_customer_code');

    expect(SalesOrder::query()->count())->toBe(0);

    // Kode ganda di perusahaan lain tidak membuat kode milik perusahaan ini ambigu.
    extWriteCustomer($foreign['company'], $foreign['branch'], 'CUST-AMB-OK');
    extWriteCustomer($foreign['company'], $foreign['branch'], 'CUST-AMB-OK');
    extWriteCustomer($t['company'], $t['branch'], 'CUST-AMB-OK');

    postJson('/api/external/v1/sales-orders', [
        'customer_code' => 'CUST-AMB-OK',
        'items' => [['product_code' => 'SO-SKU-AMB', 'quantity' => '1']],
    ], [...$headers, 'Idempotency-Key' => 'so-amb-002'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft');
});

it('menyediakan docs/openapi-external-v1.yaml valid dengan seluruh path eksternal terdaftar', function () {
    $path = base_path('docs/openapi-external-v1.yaml');

    expect(File::exists($path))->toBeTrue();

    $spec = Yaml::parseFile($path);

    expect($spec)->toBeArray()
        ->and($spec['openapi'] ?? null)->toBe('3.1.0')
        ->and($spec['servers'][0]['url'] ?? null)->toBe('https://erp.example.com/api/external/v1')
        ->and($spec['components']['securitySchemes'] ?? [])->toHaveKeys(['bearerAuth', 'apiKeyHeader']);

    $registered = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $uri = $route->uri();

        if (! str_starts_with($uri, 'api/external/v1/')) {
            continue;
        }

        $relative = '/' . ltrim(substr($uri, strlen('api/external/v1')), '/');

        foreach ($route->methods() as $method) {
            if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                continue;
            }

            $registered[$relative][strtolower($method)] = true;
        }
    }

    expect($registered)->not->toBeEmpty()
        ->and(array_keys($spec['paths'] ?? []))->toEqualCanonicalizing(array_keys($registered));

    foreach ($registered as $pathKey => $methods) {
        foreach (array_keys($methods) as $method) {
            expect(array_key_exists($method, $spec['paths'][$pathKey] ?? []))
                ->toBeTrue("Method {$method} untuk {$pathKey} tidak ada di docs/openapi-external-v1.yaml");
        }
    }

    $yaml = File::get($path);

    expect($yaml)->toContain('Idempotency-Key')
        ->toContain('Idempotent-Replayed')
        ->not->toContain('gmedia');
});

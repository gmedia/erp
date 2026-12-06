<?php

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('tax-master');

function actingAsTaxIdentityUser(array $permissions): void
{
    Sanctum::actingAs(createTestUserWithPermissions($permissions), ['*']);
}

/**
 * @return array<string, mixed>
 */
function customerPayloadWithTaxIdentity(array $overrides = []): array
{
    $branch = Branch::factory()->create();
    $category = CustomerCategory::factory()->create();

    return array_merge([
        'name' => 'PT Pelanggan Uji',
        'email' => 'pelanggan-' . uniqid() . '@example.com',
        'phone' => '081234567890',
        'address' => 'Jl. Uji No. 1',
        'branch_id' => $branch->id,
        'category_id' => $category->id,
        'status' => 'active',
        'notes' => null,
    ], $overrides);
}

test('customer menyimpan dan mengembalikan identitas pajak saat dibuat', function () {
    actingAsTaxIdentityUser(['customer', 'customer.create']);

    $response = postJson('/api/customers', customerPayloadWithTaxIdentity([
        'npwp_16' => '0123456789012345',
        'nik' => '3271012345670001',
        'nitku_22' => '0123456789012345678901',
        'is_pkp' => true,
        'pkp_number' => 'PKP-001',
        'pkp_registered_at' => '2026-01-15',
        'tax_address' => 'Jl. Pajak No. 9',
    ]));

    $response->assertCreated()
        ->assertJsonPath('data.npwp_16', '0123456789012345')
        ->assertJsonPath('data.nik', '3271012345670001')
        ->assertJsonPath('data.nitku_22', '0123456789012345678901')
        ->assertJsonPath('data.is_pkp', true)
        ->assertJsonPath('data.pkp_number', 'PKP-001')
        ->assertJsonPath('data.pkp_registered_at', '2026-01-15')
        ->assertJsonPath('data.tax_address', 'Jl. Pajak No. 9');

    assertDatabaseHas('customers', [
        'id' => $response->json('data.id'),
        'npwp_16' => '0123456789012345',
        'nitku_22' => '0123456789012345678901',
    ]);
});

test('customer menolak npwp dan nik yang tidak tepat 16 digit', function () {
    actingAsTaxIdentityUser(['customer', 'customer.create']);

    postJson('/api/customers', customerPayloadWithTaxIdentity([
        'npwp_16' => '012345678901234',
        'nik' => '32710123456700',
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['npwp_16', 'nik']);
});

test('customer menolak nitku yang tidak tepat 22 digit', function () {
    actingAsTaxIdentityUser(['customer', 'customer.create']);

    postJson('/api/customers', customerPayloadWithTaxIdentity([
        'nitku_22' => '012345678901234567890',
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['nitku_22']);
});

test('customer tanpa identitas pajak tetap valid dan mengembalikan null', function () {
    actingAsTaxIdentityUser(['customer', 'customer.create']);

    $response = postJson('/api/customers', customerPayloadWithTaxIdentity());

    $response->assertCreated()
        ->assertJsonPath('data.npwp_16', null)
        ->assertJsonPath('data.is_pkp', false);
});

test('customer update menyimpan identitas pajak dan show mengembalikannya untuk form edit', function () {
    actingAsTaxIdentityUser(['customer', 'customer.edit']);
    $customer = Customer::factory()->create();

    putJson("/api/customers/{$customer->id}", [
        'npwp_16' => '1111222233334444',
        'is_pkp' => true,
    ])->assertOk();

    getJson("/api/customers/{$customer->id}")
        ->assertOk()
        ->assertJsonPath('data.npwp_16', '1111222233334444')
        ->assertJsonPath('data.is_pkp', true);
});

test('supplier menyimpan identitas pajak dan menolak nitku yang salah panjang', function () {
    actingAsTaxIdentityUser(['supplier', 'supplier.create']);
    $branch = Branch::factory()->create();
    $category = SupplierCategory::factory()->create();

    $base = [
        'name' => 'PT Pemasok Uji',
        'email' => 'pemasok-' . uniqid() . '@example.com',
        'phone' => '081234567890',
        'address' => 'Jl. Uji No. 2',
        'branch_id' => $branch->id,
        'category_id' => $category->id,
        'status' => 'active',
    ];

    postJson('/api/suppliers', array_merge($base, [
        'npwp_16' => '0987654321098765',
        'nitku_22' => '0987654321098765432109',
    ]))->assertCreated()
        ->assertJsonPath('data.npwp_16', '0987654321098765')
        ->assertJsonPath('data.nitku_22', '0987654321098765432109');

    postJson('/api/suppliers', array_merge($base, [
        'email' => 'pemasok-' . uniqid() . '@example.com',
        'nitku_22' => '123',
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['nitku_22']);
});

test('branch menyimpan identitas pajak cabang dan mengembalikannya', function () {
    actingAsTaxIdentityUser(['branch', 'branch.create', 'branch.edit']);

    $response = postJson('/api/branches', [
        'name' => 'Cabang Pajak Uji',
        'npwp_16' => '5555666677778888',
        'nitku_22' => '5555666677778888999900',
        'is_pkp' => true,
        'tax_office_code' => '040100',
        'tax_address' => 'Jl. Cabang No. 5',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.npwp_16', '5555666677778888')
        ->assertJsonPath('data.nitku_22', '5555666677778888999900')
        ->assertJsonPath('data.is_pkp', true)
        ->assertJsonPath('data.tax_office_code', '040100')
        ->assertJsonPath('data.tax_address', 'Jl. Cabang No. 5');

    $branch = Branch::query()->where('name', 'Cabang Pajak Uji')->firstOrFail();

    putJson("/api/branches/{$branch->id}", ['npwp_16' => '12'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['npwp_16']);
});

test('supplier update parsial mengubah satu field tanpa menyentuh identitas pajak lain', function () {
    actingAsTaxIdentityUser(['supplier', 'supplier.edit']);
    $supplier = Supplier::factory()->create([
        'npwp_16' => '1111222233334444',
        'nitku_22' => '1111222233334444555566',
        'is_pkp' => true,
    ]);

    putJson("/api/suppliers/{$supplier->id}", ['tax_address' => 'Jl. Baru No. 7'])
        ->assertOk()
        ->assertJsonPath('data.tax_address', 'Jl. Baru No. 7')
        ->assertJsonPath('data.npwp_16', '1111222233334444')
        ->assertJsonPath('data.is_pkp', true);
});

test('supplier update dengan null dan string kosong mengosongkan identitas pajak', function () {
    actingAsTaxIdentityUser(['supplier', 'supplier.edit']);
    $supplier = Supplier::factory()->create([
        'npwp_16' => '1111222233334444',
        'nitku_22' => '1111222233334444555566',
        'nik' => '3271012345670001',
        'pkp_number' => 'PKP-LAMA',
        'tax_address' => 'Jl. Lama',
    ]);

    putJson("/api/suppliers/{$supplier->id}", [
        'npwp_16' => null,
        'nitku_22' => '',
        'nik' => null,
        'pkp_number' => '',
        'tax_address' => null,
    ])->assertOk()
        ->assertJsonPath('data.npwp_16', null)
        ->assertJsonPath('data.nitku_22', null)
        ->assertJsonPath('data.nik', null)
        ->assertJsonPath('data.pkp_number', null)
        ->assertJsonPath('data.tax_address', null);
});

test('customer update dengan string kosong mengosongkan identitas pajak', function () {
    actingAsTaxIdentityUser(['customer', 'customer.edit']);
    $customer = Customer::factory()->create([
        'npwp_16' => '1111222233334444',
        'nitku_22' => '1111222233334444555566',
        'pkp_number' => 'PKP-LAMA',
    ]);

    putJson("/api/customers/{$customer->id}", [
        'npwp_16' => '',
        'nitku_22' => '',
        'pkp_number' => '',
    ])->assertOk()
        ->assertJsonPath('data.npwp_16', null)
        ->assertJsonPath('data.nitku_22', null)
        ->assertJsonPath('data.pkp_number', null);
});

test('branch simpan lalu clear identitas pajak lewat update', function () {
    actingAsTaxIdentityUser(['branch', 'branch.edit']);
    $branch = Branch::factory()->create([
        'npwp_16' => '5555666677778888',
        'nitku_22' => '5555666677778888999900',
        'tax_office_code' => '040100',
        'tax_address' => 'Jl. Cabang Lama',
    ]);

    putJson("/api/branches/{$branch->id}", [
        'name' => $branch->name,
        'npwp_16' => '',
        'nitku_22' => null,
        'tax_office_code' => '',
        'tax_address' => '',
    ])->assertOk()
        ->assertJsonPath('data.npwp_16', null)
        ->assertJsonPath('data.nitku_22', null)
        ->assertJsonPath('data.tax_office_code', null);

    putJson("/api/branches/{$branch->id}", [
        'name' => $branch->name,
        'npwp_16' => '9999888877776666',
    ])->assertOk()
        ->assertJsonPath('data.npwp_16', '9999888877776666');
});

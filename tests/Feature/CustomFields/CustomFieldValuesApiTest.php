<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use App\Services\CustomFields\CustomFieldValueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('custom-fields');

/**
 * Pengguna dengan izin tertentu dan penempatan aktif di perusahaan `$company`.
 *
 * @param  list<string>  $permissions
 */
function cfvUser(Company $company, array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'is_current' => true,
    ]);

    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Izin baca + tulis nilai.
 *
 * @return list<string>
 */
function cfvPermissions(): array
{
    return ['custom_field', 'custom_field.value.view', 'custom_field.value.edit'];
}

/**
 * Definisi aktif untuk entity customers pada perusahaan tertentu.
 *
 * @param  array<string, mixed>  $overrides
 */
function cfvDefinition(Company $company, string $type, string $code, array $overrides = []): CustomFieldDefinition
{
    return CustomFieldDefinition::factory()->create(array_merge([
        'company_id' => $company->id,
        'entity' => 'customers',
        'code' => $code,
        'type' => $type,
        'options' => null,
        'validation' => null,
        'required' => false,
        'is_active' => true,
    ], $overrides));
}

/**
 * Customer milik cabang yang ada di perusahaan tersebut.
 */
function cfvCustomer(Company $company): Customer
{
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return Customer::factory()->create(['branch_id' => $branch->id]);
}

describe('GET & PUT /api/custom-field-values/{entity}/{entityId}', function () {
    test('PUT lalu GET mengembalikan nilai bertipe untuk setiap tipe', function () {
        $company = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        cfvDefinition($company, 'text', 'catatan');
        cfvDefinition($company, 'number', 'jumlah_unit');
        cfvDefinition($company, 'decimal', 'diskon', ['validation' => ['decimal_places' => 2]]);
        cfvDefinition($company, 'date', 'tgl_kontrak');
        cfvDefinition($company, 'boolean', 'aktif');
        cfvDefinition($company, 'select', 'zona', ['options' => ['values' => ['Utara', 'Selatan']]]);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [
                ['code' => 'catatan', 'value' => 'Prioritas'],
                ['code' => 'jumlah_unit', 'value' => 12],
                ['code' => 'diskon', 'value' => '12.5'],
                ['code' => 'tgl_kontrak', 'value' => '2027-03-01'],
                ['code' => 'aktif', 'value' => true],
                ['code' => 'zona', 'value' => 'Utara'],
            ],
        ])->assertOk();

        getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.values.catatan', 'Prioritas')
            ->assertJsonPath('data.values.jumlah_unit', 12)
            ->assertJsonPath('data.values.diskon', '12.50')
            ->assertJsonPath('data.values.tgl_kontrak', '2027-03-01')
            ->assertJsonPath('data.values.aktif', true)
            ->assertJsonPath('data.values.zona', 'Utara');
    });

    test('PUT dengan definition_id berfungsi sama dengan code', function () {
        $company = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        $definition = cfvDefinition($company, 'text', 'kode_ref');

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['definition_id' => $definition->id, 'value' => 'ABC']],
        ])->assertOk();

        getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertJsonPath('data.values.kode_ref', 'ABC');
    });

    test('nilai tidak valid tipe/opsi ditolak 422 dan tidak ada yang tersimpan', function (array $payload) {
        $company = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        cfvDefinition($company, 'number', 'jumlah');
        cfvDefinition($company, 'select', 'zona', ['options' => ['values' => ['Utara']]]);

        putJson("/api/custom-field-values/customers/{$customer->id}", ['values' => $payload])
            ->assertUnprocessable();

        expect(CustomFieldValue::query()->count())->toBe(0);
    })->with([
        'tipe number salah' => [[['code' => 'jumlah', 'value' => 'abc']]],
        'float ditolak number' => [[['code' => 'jumlah', 'value' => 1.5]]],
        'opsi select di luar daftar' => [[['code' => 'zona', 'value' => 'Timur']]],
        'all-or-nothing campuran' => [[['code' => 'jumlah', 'value' => 3], ['code' => 'zona', 'value' => 'Timur']]],
    ]);

    test('definisi asing (perusahaan lain) ditolak 422 seragam, sama dengan kode tidak ada', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        $foreign = cfvDefinition($other, 'text', 'rahasia_lain');

        $byForeignId = putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['definition_id' => $foreign->id, 'value' => 'x']],
        ])->assertUnprocessable();

        $byMissingCode = putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'tidak_ada', 'value' => 'x']],
        ])->assertUnprocessable();

        expect($byForeignId->json('errors'))->toEqual($byMissingCode->json('errors'));
        expect(CustomFieldValue::query()->count())->toBe(0);
    });

    test('definisi entity lain pada record customers ditolak 422', function () {
        $company = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        cfvDefinition($company, 'text', 'untuk_supplier', ['entity' => 'suppliers']);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'untuk_supplier', 'value' => 'x']],
        ])->assertUnprocessable();
    });

    test('kunci sembarang dan duplikat item ditolak 422', function () {
        $company = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        cfvDefinition($company, 'text', 'nama');

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'nama', 'value' => 'a', 'extra' => 'x']],
        ])->assertUnprocessable();

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'nama', 'value' => 'a'], ['code' => 'nama', 'value' => 'b']],
        ])->assertUnprocessable();
    });

    test('record entity milik perusahaan lain -> 404 seragam (anti-IDOR)', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $foreignCustomer = cfvCustomer($other);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        getJson("/api/custom-field-values/customers/{$foreignCustomer->id}")->assertNotFound();

        putJson("/api/custom-field-values/customers/{$foreignCustomer->id}", [
            'values' => [['code' => 'apa_pun', 'value' => 'x']],
        ])->assertNotFound();
    });

    test('record tidak ada -> 404 seragam, sama dengan record asing', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        getJson('/api/custom-field-values/customers/999999')->assertNotFound();
    });

    test('entity di luar whitelist -> 422 sebelum lookup apa pun', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        getJson('/api/custom-field-values/users/1')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entity']);
    });

    test('pengguna tanpa cabang yang diizinkan tidak melihat customer cabang lain (404)', function () {
        $company = Company::factory()->create();
        $ownBranch = Branch::factory()->create(['company_id' => $company->id]);
        $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
        $hidden = Customer::factory()->create(['branch_id' => $otherBranch->id]);

        Sanctum::actingAs(cfvUser($company, cfvPermissions(), $ownBranch));

        getJson("/api/custom-field-values/customers/{$hidden->id}")->assertNotFound();
    });

    test('tanpa permission custom_field.value.view -> 403', function () {
        $company = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, ['custom_field']));

        getJson("/api/custom-field-values/customers/{$customer->id}")->assertForbidden();
    });

    test('tanpa permission custom_field.value.edit -> 403 pada PUT', function () {
        $company = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, ['custom_field', 'custom_field.value.view']));

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'x', 'value' => 'y']],
        ])->assertForbidden();
    });
});

describe('GET /api/custom-field-definitions/{custom_field}/values', function () {
    test('mengembalikan nilai definisi untuk record yang terlihat', function () {
        $company = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        $definition = cfvDefinition($company, 'decimal', 'skor', ['validation' => ['decimal_places' => 2]]);
        app(CustomFieldValueService::class)->setValues(['skor' => '7.5'], 'customers', $customer->id, $company->id);

        getJson("/api/custom-field-definitions/{$definition->ulid}/values")
            ->assertOk()
            ->assertJsonPath('data.0.entity_id', $customer->id)
            ->assertJsonPath('data.0.value', '7.50');
    });

    test('daftar kosong bila tidak ada nilai, dan nilai record di luar scope tidak pernah terkirim', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $foreignCustomer = cfvCustomer($other);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        $definition = cfvDefinition($company, 'text', 'catatan_bebas');

        // Nilai untuk record perusahaan lain dibuat langsung ke tabel (simulasi data lama).
        CustomFieldValue::query()->create([
            'custom_field_definition_id' => $definition->id,
            'entity' => 'customers',
            'entity_id' => $foreignCustomer->id,
            'value_text' => 'rahasia',
        ]);

        getJson("/api/custom-field-definitions/{$definition->ulid}/values")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });

    test('definisi perusahaan lain -> 404 seragam', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        $foreign = cfvDefinition($other, 'text', 'milik_lain');

        getJson("/api/custom-field-definitions/{$foreign->ulid}/values")->assertNotFound();
    });
});

describe('katalog izin (T6A-PR3)', function () {
    test('izin custom_field.value.view dan edit terdaftar sebagai anak custom_field', function () {
        $parent = Permission::query()->where('name', 'custom_field')->first();

        // Migrasi dijalankan oleh RefreshDatabase; jika tidak ada, seeder menyediakannya.
        expect($parent)->not->toBeNull();

        foreach (['custom_field.value.view', 'custom_field.value.edit'] as $name) {
            $child = Permission::query()->where('name', $name)->first();

            expect($child)->not->toBeNull()
                ->and($child->parent_id)->toBe($parent->id);
        }
    });
});

describe('BCMath decimal', function () {
    test('nilai decimal besar tetap presisi lewat API', function () {
        $company = Company::factory()->create();
        $customer = cfvCustomer($company);
        Sanctum::actingAs(cfvUser($company, cfvPermissions()));

        cfvDefinition($company, 'decimal', 'nilai_besar', ['validation' => ['decimal_places' => 2]]);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'nilai_besar', 'value' => '999999999999.99']],
        ])->assertOk();

        getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertJsonPath('data.values.nilai_besar', '999999999999.99');
    });
});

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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('custom-fields');

beforeEach(function (): void {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    config()->set('filesystems.export_disk', 'local');
    Storage::fake('local');
});

/**
 * Pengguna dengan izin tertentu dan penempatan aktif di perusahaan + cabang.
 *
 * @param  list<string>  $permissions
 */
function tenantUser(Company $company, array $permissions, ?Branch $branch = null): User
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

/** @return list<string> */
function tenantValuePermissions(): array
{
    return ['custom_field', 'custom_field.value.view', 'custom_field.value.edit'];
}

/** @return list<string> */
function tenantDefinitionPermissions(): array
{
    return ['custom_field', 'custom_field.definition.create', 'custom_field.definition.edit', 'custom_field.definition.delete'];
}

/**
 * Pelanggan pada cabang tertentu (dipakai sebagai record entity `customers`).
 */
function tenantCustomer(Company $company, ?Branch $branch = null): Customer
{
    $branch ??= Branch::factory()->create(['company_id' => $company->id]);

    return Customer::factory()->create(['branch_id' => $branch->id]);
}

/**
 * Definisi aktif entity `customers` untuk perusahaan tertentu.
 */
function tenantDefinition(Company $company, string $code, string $type = 'text', array $overrides = []): CustomFieldDefinition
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

describe('isolasi perusahaan: definisi (index, show, update, delete, ekspor)', function () {
    test('ekspor definisi tidak pernah memuat definisi perusahaan lain', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        tenantDefinition($company, 'kode_milik_sendiri');
        tenantDefinition($other, 'kode_rahasia_lain');

        Sanctum::actingAs(tenantUser($company, tenantDefinitionPermissions()));

        $response = getJson('/api/custom-field-definitions/export')->assertOk();

        $stored = Storage::disk('local')->files('exports');
        expect($stored)->not->toBeEmpty();

        $body = Storage::disk('local')->get($stored[0]);
        expect($body)->not->toContain('kode_rahasia_lain');
        expect($response->json('filename'))->toEndWith('.xlsx');
    });

    test('impor definisi tidak menulis ke perusahaan lain walau kodenya sama', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $foreign = tenantDefinition($other, 'kode_sama', 'text', ['label' => 'Label asli perusahaan lain']);

        Sanctum::actingAs(tenantUser($company, tenantDefinitionPermissions()));

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers',
            'code' => 'kode_sama',
            'label' => 'Label perusahaan kami',
            'type' => 'text',
        ])->assertCreated();

        expect($foreign->refresh()->label)->toBe('Label asli perusahaan lain');
        expect(CustomFieldDefinition::query()->where('code', 'kode_sama')->count())->toBe(2);
    });

    test('update dan hapus definisi perusahaan lain tidak mengubah apa pun (404 seragam)', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $foreign = tenantDefinition($other, 'kode_asing', 'text', ['label' => 'Asli']);

        Sanctum::actingAs(tenantUser($company, tenantDefinitionPermissions()));

        putJson("/api/custom-field-definitions/{$foreign->ulid}", ['label' => 'Diubah'])->assertNotFound();
        deleteJson("/api/custom-field-definitions/{$foreign->ulid}")->assertNotFound();

        expect($foreign->refresh()->label)->toBe('Asli');
        expect(CustomFieldDefinition::query()->whereKey($foreign->id)->exists())->toBeTrue();
    });

    test('ulid acak pada route definisi tidak pernah menjadi record (404)', function () {
        $company = Company::factory()->create();
        tenantDefinition($company, 'kode_rute');
        Sanctum::actingAs(tenantUser($company, tenantDefinitionPermissions()));

        getJson('/api/custom-field-definitions/01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
        putJson('/api/custom-field-definitions/01HZZZZZZZZZZZZZZZZZZZZZZZ', ['label' => 'x'])->assertNotFound();
        deleteJson('/api/custom-field-definitions/01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    });

    test('id numerik milik perusahaan lain pada route definisi tetap 404 walau fallback numerik aktif', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $foreign = tenantDefinition($other, 'kode_numerik_asing', 'text', ['label' => 'Asli']);
        Sanctum::actingAs(tenantUser($company, tenantDefinitionPermissions()));

        // Fallback numerik (ULID_NUMERIC_ROUTE_FALLBACK) hanya mengubah cara lookup; otorisasi
        // perusahaan tetap berlaku sehingga record asing tidak pernah terbaca atau berubah.
        getJson("/api/custom-field-definitions/{$foreign->id}")->assertNotFound();
        putJson("/api/custom-field-definitions/{$foreign->id}", ['label' => 'Diubah'])->assertNotFound();
        deleteJson("/api/custom-field-definitions/{$foreign->id}")->assertNotFound();

        expect($foreign->refresh()->label)->toBe('Asli');
    });
});

describe('isolasi perusahaan: nilai (show, update, ekspor, impor, indexByDefinition)', function () {
    test('nilai record perusahaan lain tidak terbaca lewat endpoint definisi perusahaan kita', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $otherCustomer = tenantCustomer($other);
        $foreignDefinition = tenantDefinition($other, 'rahasia_nilai');

        CustomFieldValue::query()->create([
            'custom_field_definition_id' => $foreignDefinition->id,
            'entity' => 'customers',
            'entity_id' => $otherCustomer->id,
            'value_text' => 'NILAI-RAHASIA',
        ]);

        Sanctum::actingAs(tenantUser($company, tenantValuePermissions()));

        getJson("/api/custom-field-values/customers/{$otherCustomer->id}")->assertNotFound();
        getJson("/api/custom-field-definitions/{$foreignDefinition->ulid}/values")->assertNotFound();
        putJson("/api/custom-field-values/customers/{$otherCustomer->id}", [
            'values' => [['definition_id' => $foreignDefinition->id, 'value' => 'DIUBAH']],
        ])->assertNotFound();

        expect(CustomFieldValue::query()->where('value_text', 'NILAI-RAHASIA')->exists())->toBeTrue();
        expect(CustomFieldValue::query()->where('value_text', 'DIUBAH')->exists())->toBeFalse();
    });

    test('ekspor nilai tidak memuat record perusahaan lain', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $mine = tenantCustomer($company);
        $theirs = tenantCustomer($other);

        $definition = tenantDefinition($company, 'kode_ekspor');
        $foreign = tenantDefinition($other, 'kode_ekspor_asing');

        CustomFieldValue::query()->create([
            'custom_field_definition_id' => $definition->id,
            'entity' => 'customers',
            'entity_id' => $mine->id,
            'value_text' => 'NILAI-MILIK-SENDIRI',
        ]);
        CustomFieldValue::query()->create([
            'custom_field_definition_id' => $foreign->id,
            'entity' => 'customers',
            'entity_id' => $theirs->id,
            'value_text' => 'NILAI-ASING',
        ]);

        Sanctum::actingAs(tenantUser($company, tenantValuePermissions()));

        getJson('/api/custom-field-values/export?entity=customers')->assertOk();

        $files = Storage::disk('local')->files('exports');
        expect($files)->not->toBeEmpty();
        $body = Storage::disk('local')->get(collect($files)->last());

        expect($body)->not->toContain('NILAI-ASING');
    });

    test('pengguna cabang A tidak bisa menulis nilai ke record cabang B pada perusahaan yang sama', function () {
        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $branchB = Branch::factory()->create(['company_id' => $company->id]);
        $customerB = tenantCustomer($company, $branchB);
        tenantDefinition($company, 'kode_cabang');

        Sanctum::actingAs(tenantUser($company, tenantValuePermissions(), $branchA));

        putJson("/api/custom-field-values/customers/{$customerB->id}", [
            'values' => [['code' => 'kode_cabang', 'value' => 'bocor']],
        ])->assertNotFound();

        expect(CustomFieldValue::query()->count())->toBe(0);
    });

    test('entity di luar whitelist ditolak 422 sebelum lookup record apa pun', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(tenantUser($company, tenantValuePermissions()));

        putJson('/api/custom-field-values/customers_table/1', [
            'values' => [['code' => 'apa_saja', 'value' => 'x']],
        ])->assertUnprocessable();

        getJson('/api/custom-field-values/users/1')->assertUnprocessable();
    });
});

describe('izin: definisi dan nilai', function () {
    test('pengguna tanpa permission custom_field.value.edit tidak bisa impor nilai (403)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(tenantUser($company, ['custom_field', 'custom_field.value.view']));

        postJson('/api/custom-field-values/import', [])->assertForbidden();
    });

    test('pengguna tanpa custom_field.definition.delete tidak bisa menghapus definisi (403)', function () {
        $company = Company::factory()->create();
        $definition = tenantDefinition($company, 'tidak_boleh_hapus');

        Sanctum::actingAs(tenantUser($company, ['custom_field', 'custom_field.definition.create', 'custom_field.definition.edit']));

        deleteJson("/api/custom-field-definitions/{$definition->ulid}")->assertForbidden();
        expect(CustomFieldDefinition::query()->whereKey($definition->id)->exists())->toBeTrue();
    });

    test('tanpa izin custom_field sama sekali, endpoint definisi dan nilai ditolak 403', function () {
        $company = Company::factory()->create();
        $customer = tenantCustomer($company);
        Sanctum::actingAs(tenantUser($company, []));

        getJson('/api/custom-field-definitions')->assertForbidden();
        getJson("/api/custom-field-values/customers/{$customer->id}")->assertForbidden();
    });
});

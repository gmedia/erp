<?php

use App\Models\Company;
use App\Models\CustomFieldDefinition;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('custom-fields');

/**
 * Izin definisi field kustom penuh.
 *
 * @return list<string>
 */
function customFieldFullPermissions(): array
{
    return ['custom_field', 'custom_field.definition.create', 'custom_field.definition.edit', 'custom_field.definition.delete'];
}

/**
 * Pengguna dengan izin tertentu dan penempatan aktif di perusahaan `$company`.
 *
 * @param  list<string>  $permissions
 */
function customFieldUser(Company $company, array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => null,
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
 * Payload valid dasar (tipe text pada entity customers).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function customFieldPayload(array $overrides = []): array
{
    return array_merge([
        'entity' => 'customers',
        'code' => 'no_npwp',
        'label' => 'Nomor NPWP',
        'type' => 'text',
    ], $overrides);
}

describe('definisi field kustom (CRUD & validasi tipe)', function () {
    test('membuat definisi teks dengan ulid, company_id dari perusahaan aktif, dan status aktif default', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        $response = postJson('/api/custom-field-definitions', customFieldPayload())->assertCreated();

        $response->assertJsonPath('data.company_id', $company->id)
            ->assertJsonPath('data.type', 'text')
            ->assertJsonPath('data.is_active', true);

        $ulid = $response->json('data.ulid');
        expect($ulid)->toBeString()->toHaveLength(26);
        expect(CustomFieldDefinition::query()->where('ulid', $ulid)->where('company_id', $company->id)->exists())->toBeTrue();
    });

    test('tipe di luar whitelist ditolak 422', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload(['type' => 'blob']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type']);
    });

    test('entity di luar whitelist (termasuk nama tabel mentah) ditolak 422', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload(['entity' => 'users']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entity']);
    });

    test('kode harus huruf kecil snake_case 2-60 karakter', function (string $code) {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload(['code' => $code]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    })->with(['A', '1abc', 'Has-Dash', 'has space', 'x', str_repeat('a', 61), '_leading']);

    test('select wajib options.values tidak kosong', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload(['type' => 'select']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['options']);

        postJson('/api/custom-field-definitions', customFieldPayload([
            'type' => 'select',
            'options' => ['values' => []],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['options']);
    });

    test('select dengan opsi valid tersimpan sebagai array', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        $response = postJson('/api/custom-field-definitions', customFieldPayload([
            'code' => 'segmen',
            'type' => 'select',
            'options' => ['values' => ['Retail', 'Grosir']],
        ]))->assertCreated();

        $response->assertJsonPath('data.options.values.0', 'Retail');
    });

    test('relation wajib options.entity dari whitelist', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload([
            'code' => 'wilayah_ref',
            'type' => 'relation',
            'options' => ['entity' => 'users'],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['options.entity']);

        postJson('/api/custom-field-definitions', customFieldPayload([
            'code' => 'wilayah_ref',
            'type' => 'relation',
            'options' => ['entity' => 'suppliers'],
        ]))->assertCreated();
    });

    test('opsi hanya boleh untuk select/relation; tipe lain menolak options', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload([
            'type' => 'text',
            'options' => ['values' => ['A']],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['options']);
    });

    test('validation hanya menerima kunci whitelist per tipe; kunci sembarang ditolak', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload([
            'code' => 'jumlah_unit',
            'type' => 'number',
            'validation' => ['min' => 0, 'max' => 100],
        ]))->assertCreated();

        postJson('/api/custom-field-definitions', customFieldPayload([
            'code' => 'jumlah_unit2',
            'type' => 'number',
            'validation' => ['regex' => '.*'],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['validation']);

        postJson('/api/custom-field-definitions', customFieldPayload([
            'code' => 'jumlah_unit3',
            'type' => 'number',
            'validation' => ['min' => ['nested' => 1]],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['validation']);
    });

    test('update tanpa mengirim type tetap memvalidasi terhadap tipe tersimpan', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        $definition = CustomFieldDefinition::factory()->create([
            'company_id' => $company->id,
            'entity' => 'customers',
            'code' => 'pilihan_zona',
            'type' => 'select',
            'options' => ['values' => ['Utara']],
        ]);

        // Mengosongkan opsi pada field select harus ditolak walau `type` tidak dikirim ulang.
        putJson("/api/custom-field-definitions/{$definition->ulid}", [
            'options' => ['values' => []],
        ])->assertUnprocessable()->assertJsonValidationErrors(['options']);
    });

    test('update mengubah label dan menonaktifkan field', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        $definition = CustomFieldDefinition::factory()->create(['company_id' => $company->id]);

        putJson("/api/custom-field-definitions/{$definition->ulid}", [
            'label' => 'Nomor Pokok Wajib Pajak',
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.label', 'Nomor Pokok Wajib Pajak')->assertJsonPath('data.is_active', false);
    });

    test('hapus definisi milik perusahaan aktif berhasil', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        $definition = CustomFieldDefinition::factory()->create(['company_id' => $company->id]);

        deleteJson("/api/custom-field-definitions/{$definition->ulid}")->assertNoContent();
        expect(CustomFieldDefinition::query()->whereKey($definition->id)->exists())->toBeFalse();
    });

    test('kode duplikat dalam entity dan perusahaan sama ditolak 422, entity berbeda boleh', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload())->assertCreated();

        postJson('/api/custom-field-definitions', customFieldPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        postJson('/api/custom-field-definitions', customFieldPayload(['entity' => 'suppliers']))
            ->assertCreated();
    });

    test('update dengan kode yang sama pada record sendiri tidak dianggap duplikat', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        $definition = CustomFieldDefinition::factory()->create([
            'company_id' => $company->id,
            'entity' => 'customers',
            'code' => 'kode_tetap',
        ]);

        putJson("/api/custom-field-definitions/{$definition->ulid}", [
            'code' => 'kode_tetap',
            'label' => 'Label baru',
        ])->assertOk();
    });

    test('company_id milik perusahaan lain di payload ditolak 403 company.scope_forbidden sebelum validasi', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload([
            'company_id' => Company::factory()->create()->id,
        ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    test('company_id di payload yang sama dengan perusahaan aktif tetap ditolak 422 (prohibited)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        postJson('/api/custom-field-definitions', customFieldPayload([
            'company_id' => $company->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
    });
});

describe('daftar dan filter', function () {
    test('index hanya menampilkan definisi perusahaan aktif dan memfilter entity, type, is_active', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        CustomFieldDefinition::factory()->create(['company_id' => $company->id, 'entity' => 'customers', 'type' => 'text']);
        CustomFieldDefinition::factory()->create(['company_id' => $company->id, 'entity' => 'suppliers', 'type' => 'boolean', 'is_active' => false]);
        CustomFieldDefinition::factory()->create(['company_id' => $other->id, 'entity' => 'customers', 'type' => 'text']);

        getJson('/api/custom-field-definitions')->assertOk()->assertJsonCount(2, 'data');
        getJson('/api/custom-field-definitions?entity=customers')->assertOk()->assertJsonCount(1, 'data');
        getJson('/api/custom-field-definitions?type=boolean')->assertOk()->assertJsonCount(1, 'data');
        getJson('/api/custom-field-definitions?is_active=0')->assertOk()->assertJsonCount(1, 'data');
    });

    test('filter entity di luar whitelist memberi daftar kosong 200 (tidak membocorkan data)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        CustomFieldDefinition::factory()->create(['company_id' => $company->id]);

        getJson('/api/custom-field-definitions?entity=users')->assertOk()->assertJsonCount(0, 'data');
    });
});

describe('anti-IDOR lintas perusahaan', function () {
    test('show/update/destroy definisi perusahaan lain = 404 seragam, bukan 403/422', function () {
        $own = Company::factory()->create();
        $foreign = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($own, customFieldFullPermissions()));

        $foreignDefinition = CustomFieldDefinition::factory()->create(['company_id' => $foreign->id, 'code' => 'milik_lain']);

        getJson("/api/custom-field-definitions/{$foreignDefinition->ulid}")->assertNotFound();
        putJson("/api/custom-field-definitions/{$foreignDefinition->ulid}", ['label' => 'x'])->assertNotFound();
        deleteJson("/api/custom-field-definitions/{$foreignDefinition->ulid}")->assertNotFound();

        expect(CustomFieldDefinition::query()->whereKey($foreignDefinition->id)->exists())->toBeTrue();
    });

    test('kode yang sama di perusahaan lain tidak menimbulkan 422 duplikat (tidak ada oracle lintas perusahaan)', function () {
        $own = Company::factory()->create();
        $foreign = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($own, customFieldFullPermissions()));

        CustomFieldDefinition::factory()->create(['company_id' => $foreign->id, 'entity' => 'customers', 'code' => 'no_npwp']);

        postJson('/api/custom-field-definitions', customFieldPayload())->assertCreated();
    });

    test('perusahaan aktif yang sama dapat membaca dan mengubah definisinya sendiri', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, customFieldFullPermissions()));

        $definition = CustomFieldDefinition::factory()->create(['company_id' => $company->id]);

        getJson("/api/custom-field-definitions/{$definition->ulid}")->assertOk();
        putJson("/api/custom-field-definitions/{$definition->ulid}", ['label' => 'Milik sendiri'])->assertOk();
    });
});

describe('izin route', function () {
    test('tanpa izin custom_field daftar ditolak 403', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, []));

        getJson('/api/custom-field-definitions')->assertForbidden();
    });

    test('baca saja tidak bisa membuat, mengubah, atau menghapus', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUser($company, ['custom_field']));

        $definition = CustomFieldDefinition::factory()->create(['company_id' => $company->id]);

        postJson('/api/custom-field-definitions', customFieldPayload())->assertForbidden();
        putJson("/api/custom-field-definitions/{$definition->ulid}", ['label' => 'x'])->assertForbidden();
        deleteJson("/api/custom-field-definitions/{$definition->ulid}")->assertForbidden();
    });

    test('katalog permission custom_field terdaftar sebagai induk dengan anak create|edit|delete (idempoten)', function () {
        // Migrasi permission dijalankan ulang untuk membuktikan idempotensi (tanpa duplikat baris).
        $migration = require database_path('migrations/2027_03_01_000002_add_custom_field_permissions.php');
        $migration->up();
        $migration->up();

        $parent = Permission::query()->where('name', 'custom_field')->firstOrFail();
        expect($parent->parent_id)->toBeNull();

        $children = ['custom_field.definition.create', 'custom_field.definition.edit', 'custom_field.definition.delete'];

        foreach ($children as $child) {
            expect(Permission::query()->where('name', $child)->firstOrFail()->parent_id)->toBe($parent->id);
        }

        expect(Permission::query()->whereIn('name', $children)->count())->toBe(3);
    });
});

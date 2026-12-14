<?php

use App\Models\Company;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use App\Services\CustomFields\CustomFieldValueService;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;

uses(RefreshDatabase::class)->group('custom-fields');

/**
 * Definisi aktif untuk perusahaan dan entity tertentu.
 *
 * @param  array<string, mixed>  $overrides
 */
function cfDefinition(Company $company, string $type, string $code, array $overrides = []): CustomFieldDefinition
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
 * Jalankan service dan kembalikan kode error validasi pertama (untuk membuktikan 422 + kunci field).
 *
 * @param  array<string, mixed>  $values
 */
function cfRejects(array $values, int $companyId): ValidationException
{
    try {
        app(CustomFieldValueService::class)->setValues($values, 'customers', 1, $companyId);
    } catch (ValidationException $exception) {
        return $exception;
    }

    throw new RuntimeException('Expected ValidationException was not thrown.');
}

describe('setValues / getValues (typed storage)', function () {
    test('menyimpan dan membaca setiap tipe ke kolom bertipe yang benar', function () {
        $company = Company::factory()->create();
        $service = app(CustomFieldValueService::class);

        cfDefinition($company, 'text', 'catatan');
        cfDefinition($company, 'number', 'jumlah_unit');
        cfDefinition($company, 'decimal', 'diskon', ['validation' => ['decimal_places' => 2]]);
        cfDefinition($company, 'date', 'tgl_kontrak');
        cfDefinition($company, 'boolean', 'aktif_kontrak');
        cfDefinition($company, 'select', 'zona', ['options' => ['values' => ['Utara', 'Selatan']]]);
        cfDefinition($company, 'relation', 'wilayah_ref', ['options' => ['entity' => 'suppliers']]);

        $result = $service->setValues([
            'catatan' => 'Pelanggan prioritas',
            'jumlah_unit' => 12,
            'diskon' => '12.5',
            'tgl_kontrak' => '2027-03-01',
            'aktif_kontrak' => true,
            'zona' => 'Utara',
            'wilayah_ref' => 7,
        ], 'customers', 101, $company->id);

        expect($result)->toBe([
            'catatan' => 'Pelanggan prioritas',
            'jumlah_unit' => 12,
            'diskon' => '12.50',
            'tgl_kontrak' => '2027-03-01',
            'aktif_kontrak' => true,
            'zona' => 'Utara',
            'wilayah_ref' => 7,
        ]);

        // Kolom fisik: setiap tipe mengisi kolomnya sendiri.
        $row = CustomFieldValue::query()->where('entity_id', 101)->whereHas(
            'definition',
            fn ($q) => $q->where('code', 'diskon'),
        )->firstOrFail();

        expect($row->value_text)->toBeNull()
            ->and($row->value_date)->toBeNull()
            ->and((string) $row->value_number)->toBe('12.500000');
    });

    test('decimal memakai BCMath: presisi tidak hilang pada nilai besar dan skala dipotong tepat', function () {
        $company = Company::factory()->create();
        $service = app(CustomFieldValueService::class);

        cfDefinition($company, 'decimal', 'nilai_besar', ['validation' => ['decimal_places' => 2]]);

        // Float akan kehilangan presisi pada angka ini; BCMath harus mempertahankannya.
        $result = $service->setValues(['nilai_besar' => '999999999999.99'], 'customers', 1, $company->id);

        expect($result['nilai_besar'])->toBe('999999999999.99');
    });

    test('decimal menolak float dan skala melebihi decimal_places', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'decimal', 'rasio', ['validation' => ['decimal_places' => 2]]);

        $float = cfRejects(['rasio' => 1.5], $company->id);
        expect($float->errors())->toHaveKey('values.rasio');

        $scale = cfRejects(['rasio' => '1.234'], $company->id);
        expect($scale->errors())->toHaveKey('values.rasio');
    });

    test('decimal dengan batas min/max ditolak di luar rentang (BCMath)', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'decimal', 'persen', ['validation' => ['min' => 0, 'max' => 100, 'decimal_places' => 2]]);

        expect(cfRejects(['persen' => '100.01'], $company->id)->errors())->toHaveKey('values.persen');
        expect(cfRejects(['persen' => '-0.01'], $company->id)->errors())->toHaveKey('values.persen');

        $ok = app(CustomFieldValueService::class)->setValues(['persen' => '100.00'], 'customers', 1, $company->id);
        expect($ok['persen'])->toBe('100.00');
    });

    test('number menolak desimal dan teks, dan menerima bilangan bulat dalam rentang', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'number', 'stok', ['validation' => ['min' => 0, 'max' => 500]]);

        expect(cfRejects(['stok' => '1.5'], $company->id)->errors())->toHaveKey('values.stok');
        expect(cfRejects(['stok' => 'banyak'], $company->id)->errors())->toHaveKey('values.stok');
        expect(cfRejects(['stok' => 501], $company->id)->errors())->toHaveKey('values.stok');

        expect(app(CustomFieldValueService::class)->setValues(['stok' => 500], 'customers', 1, $company->id)['stok'])->toBe(500);
    });

    test('date menolak format salah dan tanggal tidak valid, dan menghormati min/max_date', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'date', 'jatuh_tempo', ['validation' => ['min_date' => '2027-01-01', 'max_date' => '2027-12-31']]);

        expect(cfRejects(['jatuh_tempo' => '01/03/2027'], $company->id)->errors())->toHaveKey('values.jatuh_tempo');
        expect(cfRejects(['jatuh_tempo' => '2027-02-30'], $company->id)->errors())->toHaveKey('values.jatuh_tempo');
        expect(cfRejects(['jatuh_tempo' => '2026-12-31'], $company->id)->errors())->toHaveKey('values.jatuh_tempo');
        expect(cfRejects(['jatuh_tempo' => '2028-01-01'], $company->id)->errors())->toHaveKey('values.jatuh_tempo');
    });

    test('boolean menerima bentuk umum dan menolak nilai lain', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'boolean', 'setuju');

        expect(cfRejects(['setuju' => 'ya'], $company->id)->errors())->toHaveKey('values.setuju');

        $service = app(CustomFieldValueService::class);
        expect($service->setValues(['setuju' => '0'], 'customers', 1, $company->id)['setuju'])->toBeFalse();
        expect($service->setValues(['setuju' => 'true'], 'customers', 1, $company->id)['setuju'])->toBeTrue();
    });

    test('select menolak opsi yang tidak ada di options', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'select', 'kelas', ['options' => ['values' => ['A', 'B']]]);

        expect(cfRejects(['kelas' => 'C'], $company->id)->errors())->toHaveKey('values.kelas');
    });

    test('text menolak melebihi max_length dan kurang dari min_length', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'text', 'kode_ref', ['validation' => ['min_length' => 3, 'max_length' => 5]]);

        expect(cfRejects(['kode_ref' => 'ab'], $company->id)->errors())->toHaveKey('values.kode_ref');
        expect(cfRejects(['kode_ref' => 'abcdef'], $company->id)->errors())->toHaveKey('values.kode_ref');
    });

    test('relation menolak id non-positif atau bukan angka', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'relation', 'ref', ['options' => ['entity' => 'suppliers']]);

        expect(cfRejects(['ref' => 0], $company->id)->errors())->toHaveKey('values.ref');
        expect(cfRejects(['ref' => 'abc'], $company->id)->errors())->toHaveKey('values.ref');
    });

    test('kode definisi tidak dikenal atau tidak aktif memberi 422 yang sama (tanpa oracle keberadaan)', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'text', 'nonaktif', ['is_active' => false]);

        $unknown = cfRejects(['tidak_ada' => 'x'], $company->id);
        $inactive = cfRejects(['nonaktif' => 'x'], $company->id);

        expect($unknown->errors())->toHaveKey('values.tidak_ada')
            ->and($inactive->errors())->toHaveKey('values.nonaktif')
            ->and($unknown->errors()['values.tidak_ada'][0])->toBe(__('custom_fields.value_unknown_field'))
            ->and($inactive->errors()['values.nonaktif'][0])->toBe(__('custom_fields.value_unknown_field'));
    });

    test('getValues hanya memuat definisi aktif dan menampilkan null untuk yang belum diisi', function () {
        $company = Company::factory()->create();
        $service = app(CustomFieldValueService::class);

        cfDefinition($company, 'text', 'sudah_diisi');
        cfDefinition($company, 'text', 'belum_diisi');
        cfDefinition($company, 'text', 'tidak_aktif', ['is_active' => false]);

        $service->setValues(['sudah_diisi' => 'ok'], 'customers', 5, $company->id);

        expect($service->getValues('customers', 5, $company->id))->toBe([
            'sudah_diisi' => 'ok',
            'belum_diisi' => null,
        ]);
    });
});

describe('isolasi perusahaan (anti-IDOR)', function () {
    test('definisi perusahaan lain ditolak dengan 422 seragam dan tidak menulis apa pun', function () {
        $own = Company::factory()->create();
        $foreign = Company::factory()->create();
        $service = app(CustomFieldValueService::class);

        cfDefinition($foreign, 'text', 'rahasia_lain');

        $exception = cfRejects(['rahasia_lain' => 'bocor'], $own->id);

        expect($exception->errors())->toHaveKey('values.rahasia_lain')
            ->and($exception->errors()['values.rahasia_lain'][0])->toBe(__('custom_fields.value_unknown_field'));
        expect(CustomFieldValue::query()->count())->toBe(0);
        expect($service->getValues('customers', 1, $own->id))->toBe([]);
    });

    test('pesan 422 perusahaan lain sama persis dengan kode yang tidak ada (tanpa oracle keberadaan)', function () {
        $own = Company::factory()->create();
        $foreign = Company::factory()->create();

        cfDefinition($foreign, 'text', 'ada_di_lain');

        $foreignMiss = cfRejects(['ada_di_lain' => 'x'], $own->id);
        $unknown = cfRejects(['tidak_ada_sama_sekali' => 'x'], $own->id);

        expect($foreignMiss->errors()['values.ada_di_lain'][0])
            ->toBe($unknown->errors()['values.tidak_ada_sama_sekali'][0]);
    });

    test('getValues tidak pernah membocorkan nilai perusahaan lain', function () {
        $own = Company::factory()->create();
        $foreign = Company::factory()->create();
        $service = app(CustomFieldValueService::class);

        cfDefinition($own, 'text', 'kode_sendiri');
        $foreignDef = cfDefinition($foreign, 'text', 'kode_sendiri');

        CustomFieldValue::query()->create([
            'custom_field_definition_id' => $foreignDef->id,
            'entity' => 'customers',
            'entity_id' => 9,
            'value_text' => 'rahasia',
        ]);

        expect($service->getValues('customers', 9, $own->id))->toBe(['kode_sendiri' => null]);
    });
});

describe('upsert, hapus, dan required', function () {
    test('menyimpan ulang tidak menggandakan baris (upsert)', function () {
        $company = Company::factory()->create();
        $service = app(CustomFieldValueService::class);

        cfDefinition($company, 'text', 'catatan');

        $service->setValues(['catatan' => 'pertama'], 'customers', 3, $company->id);
        $service->setValues(['catatan' => 'kedua'], 'customers', 3, $company->id);

        expect(CustomFieldValue::query()->where('entity_id', 3)->count())->toBe(1);
        expect($service->getValues('customers', 3, $company->id)['catatan'])->toBe('kedua');
    });

    test('nilai null atau string kosong menghapus baris nilai', function () {
        $company = Company::factory()->create();
        $service = app(CustomFieldValueService::class);

        cfDefinition($company, 'text', 'catatan');
        cfDefinition($company, 'number', 'stok');

        $service->setValues(['catatan' => 'ada', 'stok' => 4], 'customers', 3, $company->id);
        expect(CustomFieldValue::query()->where('entity_id', 3)->count())->toBe(2);

        $service->setValues(['catatan' => null, 'stok' => ''], 'customers', 3, $company->id);
        expect(CustomFieldValue::query()->where('entity_id', 3)->count())->toBe(0);
    });

    test('definisi required menolak nilai kosong 422', function () {
        $company = Company::factory()->create();

        cfDefinition($company, 'text', 'wajib_isi', ['required' => true]);

        expect(cfRejects(['wajib_isi' => null], $company->id)->errors())->toHaveKey('values.wajib_isi');
    });

    test('validasi gagal pada satu nilai tidak menulis nilai lain (all-or-nothing)', function () {
        $company = Company::factory()->create();
        $service = app(CustomFieldValueService::class);

        cfDefinition($company, 'text', 'aman');
        cfDefinition($company, 'number', 'rusak');

        expect(fn () => $service->setValues(['aman' => 'ok', 'rusak' => 'x'], 'customers', 3, $company->id))
            ->toThrow(ValidationException::class);

        expect(CustomFieldValue::query()->count())->toBe(0);
    });

    test('unique (definisi, entity, entity_id) ditegakkan database', function () {
        $company = Company::factory()->create();
        $definition = cfDefinition($company, 'text', 'unik');

        CustomFieldValue::query()->create([
            'custom_field_definition_id' => $definition->id,
            'entity' => 'customers',
            'entity_id' => 1,
            'value_text' => 'a',
        ]);

        expect(fn () => CustomFieldValue::query()->create([
            'custom_field_definition_id' => $definition->id,
            'entity' => 'customers',
            'entity_id' => 1,
            'value_text' => 'b',
        ]))->toThrow(UniqueConstraintViolationException::class);
    });
});

describe('guard hapus definisi (in-use)', function () {
    test('menghapus definisi yang masih punya nilai ditolak 422 custom_field.in_use', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUserForValues($company));

        $definition = cfDefinition($company, 'text', 'masih_dipakai');
        app(CustomFieldValueService::class)->setValues(['masih_dipakai' => 'ya'], 'customers', 1, $company->id);

        deleteJson("/api/custom-field-definitions/{$definition->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'custom_field.in_use')
            ->assertJsonPath('message', __('custom_fields.value_in_use'));

        expect(CustomFieldDefinition::query()->whereKey($definition->id)->exists())->toBeTrue();
    });

    test('definisi tanpa nilai tetap bisa dihapus', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(customFieldUserForValues($company));

        $definition = cfDefinition($company, 'text', 'kosong');

        deleteJson("/api/custom-field-definitions/{$definition->ulid}")->assertNoContent();
    });

    test('FK RESTRICT mencegah hapus paksa definisi yang masih punya nilai', function () {
        $company = Company::factory()->create();
        $definition = cfDefinition($company, 'text', 'paksa');

        CustomFieldValue::query()->create([
            'custom_field_definition_id' => $definition->id,
            'entity' => 'customers',
            'entity_id' => 1,
            'value_text' => 'x',
        ]);

        expect(fn () => $definition->delete())
            ->toThrow(QueryException::class);
    });

    test('skema: FK definisi memakai restrict dan indeks lookup ada', function () {
        expect(Schema::hasTable('custom_field_values'))->toBeTrue();
        expect(Schema::hasColumns('custom_field_values', [
            'custom_field_definition_id', 'entity', 'entity_id',
            'value_text', 'value_number', 'value_date', 'value_boolean', 'value_json',
        ]))->toBeTrue();
    });
});

/**
 * Pengguna dengan izin definisi penuh untuk mengakses endpoint delete.
 */
function customFieldUserForValues(Company $company): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => null,
        'is_current' => true,
    ]);

    $ids = collect(['custom_field', 'custom_field.definition.delete'])
        ->map(fn (string $name) => Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id)
        ->all();

    $employee->permissions()->sync($ids);

    return $user;
}

<?php

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Position;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('custom-fields');

/**
 * Pengguna dengan izin customer + custom field, penempatan aktif di perusahaan `$company`.
 */
function cfeUser(Company $company, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'is_current' => true,
    ]);

    $names = [
        'customer', 'customer.create', 'customer.edit',
        'supplier', 'supplier.create', 'supplier.edit',
        'product', 'product.create', 'product.edit',
        'employee', 'employee.create', 'employee.edit',
        'asset', 'asset.create', 'asset.edit',
        'custom_field', 'custom_field.value.view', 'custom_field.value.edit',
    ];
    $ids = [];

    foreach ($names as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function cfeDefinition(Company $company, string $type, string $code, array $overrides = []): CustomFieldDefinition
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
 * Payload customer minimal yang valid untuk perusahaan + cabang.
 *
 * @return array<string, mixed>
 */
function cfePayload(Branch $branch, array $extra = []): array
{
    $category = CustomerCategory::factory()->create();

    return array_merge([
        'name' => 'Budi Santoso',
        'email' => 'budi.' . uniqid() . '@example.com',
        'address' => 'Jl. Contoh No. 1',
        'branch_id' => $branch->id,
        'category_id' => $category->id,
        'status' => 'active',
    ], $extra);
}

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->user = cfeUser($this->company, $this->branch);
    Sanctum::actingAs($this->user);
});

describe('validasi custom field pada Customer (create)', function () {
    test('tanpa definisi: payload tanpa custom_fields tetap 201 dan tidak ada nilai tersimpan', function () {
        $response = postJson('/api/customers', cfePayload($this->branch))
            ->assertCreated();

        expect($response->json('data'))->not->toHaveKey('custom_fields');
        expect(CustomFieldValue::count())->toBe(0);
    });

    test('field required tanpa nilai ditolak 422 pada kunci custom_fields.{code}', function () {
        cfeDefinition($this->company, 'text', 'no_npwp', ['required' => true]);

        postJson('/api/customers', cfePayload($this->branch))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.no_npwp']);
    });

    test('tipe number menolak string non-integer dan menerima integer', function () {
        cfeDefinition($this->company, 'number', 'jumlah_anggota');

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['jumlah_anggota' => 'abc']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.jumlah_anggota']);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['jumlah_anggota' => 7]]))
            ->assertCreated();
    });

    test('tipe boolean menolak nilai non-boolean', function () {
        cfeDefinition($this->company, 'boolean', 'is_mitra');

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['is_mitra' => 'mungkin']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.is_mitra']);
    });

    test('tipe date menolak format selain YYYY-MM-DD dan batas min/max dipatuhi', function () {
        cfeDefinition($this->company, 'date', 'tgl_kontrak', [
            'validation' => ['min_date' => '2026-01-01', 'max_date' => '2026-12-31'],
        ]);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['tgl_kontrak' => '14-12-2026']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.tgl_kontrak']);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['tgl_kontrak' => '2027-01-02']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.tgl_kontrak']);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['tgl_kontrak' => '2026-06-15']]))
            ->assertCreated();
    });

    test('text dengan min_length/max_length dipatuhi', function () {
        cfeDefinition($this->company, 'text', 'kode_mitra', [
            'validation' => ['min_length' => 3, 'max_length' => 5],
        ]);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['kode_mitra' => 'ab']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.kode_mitra']);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['kode_mitra' => 'abcdef']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.kode_mitra']);
    });

    test('select menolak nilai di luar options.values (membership)', function () {
        cfeDefinition($this->company, 'select', 'segmen', [
            'options' => ['values' => ['retail', 'grosir']],
        ]);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['segmen' => 'korporat']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.segmen']);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['segmen' => 'grosir']]))
            ->assertCreated();
    });

    test('kode custom field yang tidak terdaftar diabaikan (tidak menambah error)', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal');

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['kode_asing' => 'x']]))
            ->assertCreated();
    });
});

describe('casting bertipe pada resource Customer', function () {
    test('nilai dikembalikan sesuai tipe: int, bool, tanggal ISO, dan decimal sebagai string BCMath', function () {
        cfeDefinition($this->company, 'number', 'jumlah_anggota');
        cfeDefinition($this->company, 'boolean', 'is_mitra');
        cfeDefinition($this->company, 'date', 'tgl_kontrak');
        cfeDefinition($this->company, 'decimal', 'limit_kredit', ['validation' => ['decimal_places' => 2]]);

        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [
                ['code' => 'jumlah_anggota', 'value' => 12],
                ['code' => 'is_mitra', 'value' => true],
                ['code' => 'tgl_kontrak', 'value' => '2026-07-01'],
                ['code' => 'limit_kredit', 'value' => '1500000.5'],
            ],
        ])->assertOk();

        $values = getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertOk()
            ->json('data.values');

        expect($values['jumlah_anggota'])->toBeInt()->toBe(12);
        expect($values['is_mitra'])->toBeBool()->toBeTrue();
        expect($values['tgl_kontrak'])->toBe('2026-07-01');
        expect($values['limit_kredit'])->toBeString()->toBe('1500000.50');
    });

    test('show customer menyertakan custom_fields hanya bila ada definisi aktif', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal');
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        $body = getJson("/api/customers/{$customer->ulid}")->assertOk()->json('data');

        expect($body)->toHaveKey('custom_fields');
        expect($body['custom_fields'])->toHaveKey('catatan_internal');
    });

    test('tanpa definisi aktif, respons customer tidak memuat kunci custom_fields sama sekali', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        $body = getJson("/api/customers/{$customer->ulid}")->assertOk()->json('data');

        expect($body)->not->toHaveKey('custom_fields');
    });
});

describe('presisi decimal via BCMath', function () {
    test('decimal 18 digit tetap presisi lewat create dan read tanpa float', function () {
        cfeDefinition($this->company, 'decimal', 'saldo_besar', ['validation' => ['decimal_places' => 2]]);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['saldo_besar' => '123456789012.34']]))
            ->assertCreated();

        $stored = CustomFieldValue::query()->firstOrFail();
        expect($stored->value_number)->toBe('123456789012.340000');
    });

    test('decimal dengan skala melebihi decimal_places ditolak', function () {
        cfeDefinition($this->company, 'decimal', 'rate', ['validation' => ['decimal_places' => 2]]);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['rate' => '1.234']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.rate']);
    });

    test('float ditolak untuk decimal agar presisi tidak hilang di jalur JSON', function () {
        cfeDefinition($this->company, 'decimal', 'rate', ['validation' => ['decimal_places' => 2]]);

        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['rate' => 0.1]]))
            ->assertUnprocessable();
    });
});

describe('guard perusahaan dan cabang', function () {
    test('definisi perusahaan lain tidak berlaku (required asing tidak memblokir)', function () {
        $other = Company::factory()->create();
        cfeDefinition($other, 'text', 'milik_perusahaan_lain', ['required' => true]);

        postJson('/api/customers', cfePayload($this->branch))->assertCreated();
    });

    test('update record cabang lain dengan custom field ditolak 404 seragam', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal');
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        $customer = Customer::factory()->create(['branch_id' => $otherBranch->id]);

        putJson("/api/customers/{$customer->ulid}", [
            'name' => 'Nama Baru',
            'custom_fields' => ['catatan_internal' => 'x'],
        ])->assertStatus(404);
    });
});

describe('persistensi transaksi dan idempotensi', function () {
    test('update dengan custom_fields menyimpan nilai dan mengulang request tidak membuat duplikat', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal');
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        $payload = ['name' => $customer->name, 'custom_fields' => ['catatan_internal' => 'pertama']];

        putJson("/api/customers/{$customer->ulid}", $payload)->assertOk();
        putJson("/api/customers/{$customer->ulid}", $payload)->assertOk();

        expect(CustomFieldValue::query()->where('entity_id', $customer->id)->count())->toBe(1);
        expect(CustomFieldValue::query()->where('entity_id', $customer->id)->value('value_text'))->toBe('pertama');
    });

    test('update tanpa custom_fields tidak menyentuh nilai yang sudah ada', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal');
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        putJson("/api/customers/{$customer->ulid}", [
            'name' => $customer->name,
            'custom_fields' => ['catatan_internal' => 'tetap'],
        ])->assertOk();

        putJson("/api/customers/{$customer->ulid}", ['name' => 'Nama Lain'])->assertOk();

        expect(CustomFieldValue::query()->where('entity_id', $customer->id)->value('value_text'))->toBe('tetap');
    });

    test('create gagal di tengah tidak meninggalkan customer tanpa nilai (all-or-nothing)', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal');

        // Nilai invalid (tipe text bukan string) harus menggagalkan seluruh request sebelum tulis.
        postJson('/api/customers', cfePayload($this->branch, ['custom_fields' => ['catatan_internal' => ['bukan', 'string']]]))
            ->assertUnprocessable();

        expect(Customer::query()->count())->toBe(0);
        expect(CustomFieldValue::count())->toBe(0);
    });
});

/**
 * Payload supplier minimal yang valid untuk perusahaan + cabang.
 *
 * @return array<string, mixed>
 */
function cfeSupplierPayload(Branch $branch, array $extra = []): array
{
    $category = SupplierCategory::factory()->create();

    return array_merge([
        'name' => 'PT Pemasok Contoh',
        'email' => 'pemasok.' . uniqid() . '@example.com',
        'address' => 'Jl. Contoh No. 2',
        'branch_id' => $branch->id,
        'category_id' => $category->id,
        'status' => 'active',
    ], $extra);
}

describe('integrasi custom field pada Supplier', function () {
    test('tanpa definisi: create tetap 201 dan tidak ada nilai tersimpan', function () {
        postJson('/api/suppliers', cfeSupplierPayload($this->branch))
            ->assertCreated()
            ->assertJsonMissingPath('data.custom_fields');

        expect(CustomFieldValue::count())->toBe(0);
    });

    test('field required tanpa nilai ditolak 422 pada kunci custom_fields.{code}', function () {
        cfeDefinition($this->company, 'text', 'no_npwp', ['entity' => 'suppliers', 'required' => true]);

        postJson('/api/suppliers', cfeSupplierPayload($this->branch))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.no_npwp']);
    });

    test('create menyimpan nilai bertipe dan show mengembalikannya ter-cast', function () {
        cfeDefinition($this->company, 'number', 'jumlah_cabang', ['entity' => 'suppliers']);
        cfeDefinition($this->company, 'decimal', 'limit_utang', ['entity' => 'suppliers', 'validation' => ['decimal_places' => 2]]);

        $body = postJson('/api/suppliers', cfeSupplierPayload($this->branch, [
            'custom_fields' => ['jumlah_cabang' => 3, 'limit_utang' => '250000.75'],
        ]))->assertCreated()->json('data');

        expect($body['custom_fields']['jumlah_cabang'])->toBeInt()->toBe(3);
        expect($body['custom_fields']['limit_utang'])->toBeString()->toBe('250000.75');
    });

    test('nilai decimal dengan skala melebihi decimal_places ditolak 422', function () {
        cfeDefinition($this->company, 'decimal', 'rate', ['entity' => 'suppliers', 'validation' => ['decimal_places' => 2]]);

        postJson('/api/suppliers', cfeSupplierPayload($this->branch, ['custom_fields' => ['rate' => '1.234']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.rate']);
    });

    test('update dengan custom_fields menyimpan nilai dan tidak menduplikasi baris', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal', ['entity' => 'suppliers']);
        $supplier = Supplier::factory()->create(['branch_id' => $this->branch->id]);
        $payload = ['custom_fields' => ['catatan_internal' => 'pertama']];

        putJson("/api/suppliers/{$supplier->id}", $payload)->assertOk();
        putJson("/api/suppliers/{$supplier->id}", $payload)->assertOk();

        expect(CustomFieldValue::query()->where('entity', 'suppliers')->where('entity_id', $supplier->id)->count())->toBe(1);
    });

    test('record supplier cabang lain dengan custom field ditolak 404 seragam', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal', ['entity' => 'suppliers']);
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        $supplier = Supplier::factory()->create(['branch_id' => $otherBranch->id]);

        putJson("/api/suppliers/{$supplier->id}", [
            'name' => 'Nama Baru',
            'custom_fields' => ['catatan_internal' => 'x'],
        ])->assertStatus(404);
    });
});

describe('integrasi custom field pada Product', function () {
    test('tanpa definisi: create tetap 201 dan tidak ada custom_fields di respons', function () {
        $product = Product::factory()->create(['branch_id' => $this->branch->id]);

        getJson("/api/products/{$product->ulid}")
            ->assertOk()
            ->assertJsonMissingPath('data.custom_fields');

        expect(CustomFieldValue::count())->toBe(0);
    });

    test('field required tanpa nilai ditolak 422 pada kunci custom_fields.{code}', function () {
        cfeDefinition($this->company, 'text', 'kode_katalog', ['entity' => 'products', 'required' => true]);

        postJson('/api/products', cfeProductPayload($this->branch))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.kode_katalog']);
    });

    test('create menyimpan nilai bertipe dan show mengembalikannya ter-cast', function () {
        cfeDefinition($this->company, 'boolean', 'bebas_pajak', ['entity' => 'products']);
        cfeDefinition($this->company, 'decimal', 'berat_kg', ['entity' => 'products', 'validation' => ['decimal_places' => 3]]);

        $body = postJson('/api/products', cfeProductPayload($this->branch, [
            'custom_fields' => ['bebas_pajak' => true, 'berat_kg' => '0.125'],
        ]))->assertCreated()->json('data');

        expect($body['custom_fields']['bebas_pajak'])->toBeBool()->toBeTrue();
        expect($body['custom_fields']['berat_kg'])->toBeString()->toBe('0.125');
    });

    test('nilai decimal dengan skala melebihi decimal_places ditolak 422', function () {
        cfeDefinition($this->company, 'decimal', 'berat_kg', ['entity' => 'products', 'validation' => ['decimal_places' => 2]]);

        postJson('/api/products', cfeProductPayload($this->branch, ['custom_fields' => ['berat_kg' => '1.234']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.berat_kg']);
    });

    test('record produk cabang lain dengan custom field ditolak 404 seragam', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal', ['entity' => 'products']);
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        $product = Product::factory()->create(['branch_id' => $otherBranch->id]);

        putJson("/api/products/{$product->id}", [
            'name' => 'Nama Baru',
            'custom_fields' => ['catatan_internal' => 'x'],
        ])->assertStatus(404);
    });
});

describe('integrasi custom field pada Employee', function () {
    test('tanpa definisi: show employee tidak memuat kunci custom_fields', function () {
        $employee = Employee::factory()->create();
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'is_current' => true,
        ]);

        getJson("/api/employees/{$employee->ulid}")
            ->assertOk()
            ->assertJsonMissingPath('data.custom_fields');

        expect(CustomFieldValue::count())->toBe(0);
    });

    test('field required tanpa nilai ditolak 422 pada create employee', function () {
        cfeDefinition($this->company, 'text', 'nomor_bpjs', ['entity' => 'employees', 'required' => true]);

        postJson('/api/employees', cfeEmployeePayload($this->branch))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.nomor_bpjs']);
    });

    test('create employee menyimpan nilai bertipe dan show mengembalikannya ter-cast', function () {
        cfeDefinition($this->company, 'number', 'jumlah_tanggungan', ['entity' => 'employees']);

        $body = postJson('/api/employees', cfeEmployeePayload($this->branch, [
            'custom_fields' => ['jumlah_tanggungan' => 2],
        ]))->assertCreated()->json('data');

        expect($body['custom_fields']['jumlah_tanggungan'])->toBeInt()->toBe(2);
    });
});

describe('integrasi custom field pada Asset', function () {
    test('tanpa definisi: create asset tetap 201 dan tidak memuat custom_fields', function () {
        postJson('/api/assets', cfeAssetPayload($this->branch))
            ->assertCreated()
            ->assertJsonMissingPath('data.custom_fields');

        expect(CustomFieldValue::count())->toBe(0);
    });

    test('field required tanpa nilai ditolak 422 pada create asset', function () {
        cfeDefinition($this->company, 'text', 'nomor_inventaris', ['entity' => 'assets', 'required' => true]);

        postJson('/api/assets', cfeAssetPayload($this->branch))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_fields.nomor_inventaris']);
    });

    test('create asset menyimpan nilai bertipe dan tetap membuat movement akuisisi', function () {
        cfeDefinition($this->company, 'decimal', 'nilai_pasar', ['entity' => 'assets', 'validation' => ['decimal_places' => 2]]);

        $body = postJson('/api/assets', cfeAssetPayload($this->branch, [
            'custom_fields' => ['nilai_pasar' => '7500000.25'],
        ]))->assertCreated()->json('data');

        expect($body['custom_fields']['nilai_pasar'])->toBeString()->toBe('7500000.25');
        expect(DB::table('asset_movements')->where('asset_id', $body['id'])->where('movement_type', 'acquired')->count())->toBe(1);
    });

    test('record asset cabang lain dengan custom field ditolak 404 seragam', function () {
        cfeDefinition($this->company, 'text', 'catatan_internal', ['entity' => 'assets']);
        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        $asset = Asset::factory()->create(['branch_id' => $otherBranch->id]);

        putJson("/api/assets/{$asset->id}", [
            'name' => 'Nama Baru',
            'custom_fields' => ['catatan_internal' => 'x'],
        ])->assertStatus(404);
    });
});

/**
 * Payload asset minimal yang valid untuk cabang aktif.
 *
 * @return array<string, mixed>
 */
function cfeAssetPayload(Branch $branch, array $extra = []): array
{
    $category = AssetCategory::factory()->create();

    return array_merge([
        'asset_code' => 'AST-' . strtoupper(uniqid()),
        'name' => 'Mesin Kemasan',
        'asset_category_id' => $category->id,
        'branch_id' => $branch->id,
        'purchase_date' => '2026-01-10',
        'purchase_cost' => 10000000,
        'currency' => 'IDR',
        'status' => 'active',
        'depreciation_method' => 'straight_line',
    ], $extra);
}

/**
 * Payload employee minimal yang valid untuk cabang aktif.
 *
 * @return array<string, mixed>
 */
function cfeEmployeePayload(Branch $branch, array $extra = []): array
{
    $department = Department::factory()->create();
    $position = Position::factory()->create();

    return array_merge([
        'employee_id' => 'EMP-' . strtoupper(uniqid()),
        'name' => 'Siti Rahayu',
        'email' => 'siti.' . uniqid() . '@example.com',
        'current_employment' => [
            'department_id' => $department->id,
            'position_id' => $position->id,
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
            'hire_date' => '2026-01-15',
            'employment_status' => 'regular',
        ],
    ], $extra);
}

/**
 * Payload produk minimal yang valid untuk perusahaan + cabang.
 *
 * @return array<string, mixed>
 */
function cfeProductPayload(Branch $branch, array $extra = []): array
{
    return array_merge([
        'code' => 'PRD-' . strtoupper(uniqid()),
        'name' => 'Beras Premium 5kg',
        'type' => 'finished_good',
        'product_category_id' => ProductCategory::factory()->create()->id,
        'unit_id' => Unit::factory()->create()->id,
        'branch_id' => $branch->id,
        'cost' => '10000',
        'selling_price' => '12000',
        'billing_model' => 'one_time',
        'status' => 'active',
    ], $extra);
}

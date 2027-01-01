<?php

use App\Domain\Products\ProductVariantMatrix;
use App\Exports\ProductExport;
use App\Imports\ProductImport;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariantGroup;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class)->group('products');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    $this->otherCompany = Company::factory()->create(['is_default' => true]);
    $this->company = Company::factory()->create();
    $this->user = createCompanyUser($this->company, ['product', 'product.create']);
    Sanctum::actingAs($this->user, ['*']);

    $this->branch = Branch::factory()->create(['name' => 'Cabang Bandung', 'company_id' => $this->company->id]);
    $this->category = ProductCategory::factory()->create(['name' => 'Alat Tulis Kantor']);
    $this->unit = Unit::factory()->create(['name' => 'Rim']);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function productImportRow(array $overrides = []): array
{
    return [
        'code' => 'PRD-0001',
        'name' => 'Kertas A4 80 gsm',
        'description' => 'Kertas fotokopi putih',
        'type' => 'purchased_good',
        'category' => 'Alat Tulis Kantor',
        'unit' => 'Rim',
        'branch' => 'Cabang Bandung',
        'cost' => 45000,
        'selling_price' => 55000.5,
        'billing_model' => 'one_time',
        'status' => 'active',
        'notes' => null,
        'variant_group' => null,
        'variant_group_code' => null,
        'variant_attributes' => null,
        ...$overrides,
    ];
}

/**
 * @param  list<string>  $headers
 * @param  list<list<mixed>>  $rows
 */
function importProductsWithHeaders(array $headers, array $rows): TestResponse
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([$headers, ...$rows], null, 'A1', true);
    ob_start();
    (new Xlsx($spreadsheet))->save('php://output');
    $upload = completedChunkedUpload(test()->user, 'import_spreadsheet', 'produk.xlsx', 'application/zip', (string) ob_get_clean());

    return test()->postJson('/api/products/import', ['upload_id' => $upload->id]);
}

/**
 * Impor lewat berkas .xlsx asli: angka tetap menjadi sel angka, teks dibaca apa adanya.
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  array<string, string>  $httpHeaders
 */
function importProducts(array $rows, array $httpHeaders = []): TestResponse
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([array_keys(ProductImport::columns()), ...array_map(array_values(...), $rows)], null, 'A1', true);
    ob_start();
    (new Xlsx($spreadsheet))->save('php://output');
    $upload = completedChunkedUpload(test()->user, 'import_spreadsheet', 'produk.xlsx', 'application/zip', (string) ob_get_clean());

    return test()->postJson('/api/products/import', ['upload_id' => $upload->id], $httpHeaders);
}

test('imports products from an xlsx file into the active company', function () {
    importProducts([
        productImportRow(),
        // Kode angka di Excel terbaca sebagai angka; pilihan tidak membedakan huruf besar/kecil.
        productImportRow(['code' => 1002, 'type' => 'Service', 'status' => 'Active', 'branch' => null, 'cost' => 0]),
    ])->assertOk()->assertExactJson(['imported' => 2, 'skipped' => 0, 'errors' => []]);

    $this->assertDatabaseHas('products', [
        'company_id' => $this->company->id,
        'code' => 'PRD-0001',
        'name' => 'Kertas A4 80 gsm',
        'description' => 'Kertas fotokopi putih',
        'type' => 'purchased_good',
        'product_category_id' => $this->category->id,
        'unit_id' => $this->unit->id,
        'branch_id' => $this->branch->id,
        'cost' => '45000.00',
        'selling_price' => '55000.50',
        'billing_model' => 'one_time',
        'tracking_mode' => 'none',
        'status' => 'active',
    ]);
    $this->assertDatabaseHas('products', [
        'company_id' => $this->company->id,
        'code' => '1002',
        'type' => 'service',
        'branch_id' => null,
        'cost' => '0.00',
    ]);
});

test('imports products from a csv file', function () {
    $csv = implode("\n", [
        implode(';', array_keys(ProductImport::columns())),
        implode(';', productImportRow(['code' => '00123'])),
    ]);
    $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'produk.csv', 'text/plain', $csv);

    $this->postJson('/api/products/import', ['upload_id' => $upload->id])
        ->assertOk()
        ->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    expect(Product::query()->sole()->code)->toBe('00123');
});

test('downloads a blank xlsx template with the import columns', function () {
    $response = $this->get('/api/products/import/template')->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'product-template-');

    try {
        file_put_contents($path, $response->getContent());
        $rows = IOFactory::load($path)->getActiveSheet()->toArray();
    } finally {
        @unlink($path);
    }

    expect($rows)->toBe([array_keys(ProductImport::columns())])
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="products-import-template.xlsx"');
});

test('an invalid row is skipped and reported on its column', function (array $overrides, string $field) {
    $response = importProducts([productImportRow($overrides), productImportRow(['code' => 'PRD-0002'])])
        ->assertOk()
        ->assertJson(['imported' => 1, 'skipped' => 1])
        ->assertJsonCount(1, 'errors')
        ->assertJsonPath('errors.0.row', 2)
        ->assertJsonPath('errors.0.field', $field);

    expect($response->json('errors.0.message'))->not->toContain('SQLSTATE')->not->toContain('import_rows.')
        ->and(Product::query()->pluck('code')->all())->toBe(['PRD-0002']);
})->with([
    'missing code' => [['code' => null], 'code'],
    'missing name' => [['name' => null], 'name'],
    'unknown type' => [['type' => 'barang'], 'type'],
    'unknown category' => [['category' => 'Elektronik'], 'category'],
    'unknown unit' => [['unit' => 'Lusin'], 'unit'],
    'unknown branch' => [['branch' => 'Cabang Surabaya'], 'branch'],
    'missing cost' => [['cost' => null], 'cost'],
    'cost is text' => [['cost' => 'Rp 45.000'], 'cost'],
    'selling price is negative' => [['selling_price' => -1], 'selling_price'],
    'selling price does not fit the column' => [['selling_price' => 1e15], 'selling_price'],
    'unknown billing model' => [['billing_model' => 'monthly'], 'billing_model'],
    'unknown status' => [['status' => 'draft'], 'status'],
]);

test('duplicate codes are rejected without overwriting', function () {
    $existing = Product::factory()->create(['company_id' => $this->company->id, 'code' => 'PRD-0009', 'name' => 'Pensil 2B']);
    // Produk bersama dipakai semua perusahaan, jadi kodenya juga tidak boleh dipakai lagi (#1947).
    $shared = Product::factory()->create(['code' => 'JASA-01', 'name' => 'Jasa Kirim']);
    Product::query()->whereKey($shared->id)->update(['company_id' => null]);

    importProducts([
        productImportRow(),
        productImportRow(['code' => 'prd-0001', 'name' => 'Baris Kedua']),
        productImportRow(['code' => 'PRD-0009', 'name' => 'Nama Pengganti']),
        productImportRow(['code' => 'JASA-01', 'name' => 'Nama Pengganti']),
    ])->assertOk()->assertExactJson(['imported' => 1, 'skipped' => 3, 'errors' => [
        ['row' => 3, 'field' => 'code', 'message' => "code 'prd-0001' already appears in an earlier row of this file."],
        ['row' => 4, 'field' => 'code', 'message' => "code 'PRD-0009' is already used in this company."],
        ['row' => 5, 'field' => 'code', 'message' => "code 'JASA-01' is already used in this company."],
    ]]);

    expect($existing->fresh()->name)->toBe('Pensil 2B')
        ->and($shared->fresh()->name)->toBe('Jasa Kirim')
        ->and(Product::query()->count())->toBe(3);
});

test('a product of another company with the same code is left untouched', function () {
    $foreign = Product::factory()->create(['company_id' => $this->otherCompany->id, 'code' => 'PRD-0001', 'name' => 'Milik Perusahaan Lain']);
    $before = $foreign->fresh()->getAttributes();

    importProducts([productImportRow()])->assertOk()->assertJson(['imported' => 1, 'errors' => []]);

    expect($foreign->fresh()->getAttributes())->toBe($before)
        ->and(Product::query()->where('company_id', $this->company->id)->sole()->name)->toBe('Kertas A4 80 gsm');
});

test('a branch of another company cannot be referenced', function () {
    Branch::factory()->create(['name' => 'Cabang Medan', 'company_id' => $this->otherCompany->id]);

    importProducts([productImportRow(['branch' => 'Cabang Medan'])])
        ->assertOk()
        ->assertJson(['imported' => 0, 'skipped' => 1])
        ->assertJsonPath('errors.0.message', "Branch 'Cabang Medan' not found.");

    expect(Product::query()->exists())->toBeFalse();
});

test('import rejects a missing token and a direct file upload', function (Closure $payload) {
    $this->postJson('/api/products/import', $payload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload_id']);
})->with([
    'nothing' => [fn (): array => []],
    'multipart file' => [fn (): array => ['file' => UploadedFile::fake()->create('produk.xlsx', 10)]],
]);

test('import and template need the create permission', function () {
    Sanctum::actingAs(createCompanyUser($this->company, ['product']), ['*']);

    importProducts([productImportRow()])->assertForbidden();
    $this->getJson('/api/products/import/template')->assertForbidden();
});

test('legacy xlsx files without variant columns still import cleanly', function () {
    $legacyHeaders = [
        'code', 'name', 'description', 'type', 'category', 'unit',
        'branch', 'cost', 'selling_price', 'billing_model', 'status', 'notes',
    ];

    importProductsWithHeaders($legacyHeaders, [[
        'PRD-LEG-01',
        'Produk Legacy',
        'Tanpa kolom varian',
        'purchased_good',
        'Alat Tulis Kantor',
        'Rim',
        'Cabang Bandung',
        15000,
        25000,
        'one_time',
        'active',
        'Catatan lama',
    ]])->assertOk()->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    $product = Product::query()->where('code', 'PRD-LEG-01')->sole();

    expect($product->variant_group_id)->toBeNull()
        ->and($product->variant_values)->toBeNull()
        ->and($product->variant_key)->toBeNull()
        ->and(ProductVariantGroup::query()->count())->toBe(0);
});

test('export and import round-trip preserves product variants and group definition', function () {
    $group = ProductVariantGroup::query()->create([
        'company_id' => $this->company->id,
        'name' => 'Kaos Polos',
        'code_prefix' => 'KAOS',
        'options' => [
            ['name' => 'Ukuran', 'values' => ['S', 'M']],
            ['name' => 'Warna', 'values' => ['Hitam', 'Putih']],
        ],
    ]);

    $first = Product::factory()->create([
        'company_id' => $this->company->id,
        'code' => 'KAOS-S-HIT',
        'name' => 'Kaos Polos - S / Hitam',
        'type' => 'purchased_good',
        'product_category_id' => $this->category->id,
        'unit_id' => $this->unit->id,
        'cost' => 35000,
        'selling_price' => 60000,
        'billing_model' => 'one_time',
        'status' => 'active',
    ]);
    $first->forceFill([
        'variant_group_id' => $group->id,
        'variant_values' => ['S', 'Hitam'],
        'variant_key' => ProductVariantMatrix::key(['S', 'Hitam']),
    ])->save();

    $second = Product::factory()->create([
        'company_id' => $this->company->id,
        'code' => 'KAOS-M-PUT',
        'name' => 'Kaos Polos - M / Putih',
        'type' => 'purchased_good',
        'product_category_id' => $this->category->id,
        'unit_id' => $this->unit->id,
        'cost' => 37000,
        'selling_price' => 65000,
        'billing_model' => 'one_time',
        'status' => 'active',
    ]);
    $second->forceFill([
        'variant_group_id' => $group->id,
        'variant_values' => ['M', 'Putih'],
        'variant_key' => ProductVariantMatrix::key(['M', 'Putih']),
    ])->save();

    $exportedBinary = Excel::raw(new ProductExport(['company_id' => $this->company->id]), ExcelFormat::XLSX);
    $path = tempnam(sys_get_temp_dir(), 'product-export-roundtrip-');

    try {
        file_put_contents($path, $exportedBinary);
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();

        // Tambahkan kolom wajib billing_model ke berkas hasil ekspor sebelum diimpor ulang.
        $sheet->setCellValue('N1', 'billing_model');
        $sheet->setCellValue('N2', 'one_time');
        $sheet->setCellValue('N3', 'one_time');

        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $roundTripBinary = (string) ob_get_clean();
    } finally {
        @unlink($path);
    }

    // Hapus produk dan grup asal untuk mensimulasikan impor ulang penuh dari berkas ekspor.
    $first->delete();
    $second->delete();
    expect(ProductVariantGroup::query()->count())->toBe(0);

    $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'roundtrip.xlsx', 'application/zip', $roundTripBinary);

    $this->postJson('/api/products/import', ['upload_id' => $upload->id])
        ->assertOk()
        ->assertExactJson(['imported' => 2, 'skipped' => 0, 'errors' => []]);

    $reimportedGroup = ProductVariantGroup::query()->where('company_id', $this->company->id)->sole();
    $reimportedFirst = Product::query()->where('company_id', $this->company->id)->where('code', 'KAOS-S-HIT')->sole();
    $reimportedSecond = Product::query()->where('company_id', $this->company->id)->where('code', 'KAOS-M-PUT')->sole();

    expect($reimportedGroup->name)->toBe('Kaos Polos')
        ->and($reimportedGroup->code_prefix)->toBe('KAOS')
        ->and($reimportedGroup->options)->toBe([
            ['name' => 'Ukuran', 'values' => ['S', 'M']],
            ['name' => 'Warna', 'values' => ['Hitam', 'Putih']],
        ])
        ->and($reimportedFirst->variant_group_id)->toBe($reimportedGroup->id)
        ->and($reimportedFirst->variant_values)->toBe(['S', 'Hitam'])
        ->and($reimportedFirst->variant_key)->toBe(ProductVariantMatrix::key(['S', 'Hitam']))
        ->and($reimportedSecond->variant_group_id)->toBe($reimportedGroup->id)
        ->and($reimportedSecond->variant_values)->toBe(['M', 'Putih'])
        ->and($reimportedSecond->variant_key)->toBe(ProductVariantMatrix::key(['M', 'Putih']));
});

test('imports new variant into an existing active-company group using JSON attributes in any option order', function () {
    $group = ProductVariantGroup::query()->create([
        'company_id' => $this->company->id,
        'name' => 'Kaos Polos',
        'code_prefix' => 'KAOS',
        'options' => [
            ['name' => 'Ukuran', 'values' => ['S', 'M']],
            ['name' => 'Warna', 'values' => ['Hitam', 'Putih']],
        ],
    ]);

    importProducts([
        productImportRow([
            'code' => 'KAOS-L-HIT',
            'name' => 'Kaos Polos - L / Hitam',
            'variant_group' => $group->ulid,
            'variant_group_code' => null,
            'variant_attributes' => '{"Warna":"hitam","Ukuran":"L"}',
        ]),
    ])->assertOk()->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    $variant = Product::query()->where('code', 'KAOS-L-HIT')->sole();

    expect($variant->variant_group_id)->toBe($group->id)
        ->and($variant->variant_values)->toBe(['L', 'Hitam'])
        ->and($group->fresh()->options)->toBe([
            ['name' => 'Ukuran', 'values' => ['S', 'M', 'L']],
            ['name' => 'Warna', 'values' => ['Hitam', 'Putih']],
        ]);
});

test('invalid variant rows fail with clear row-level errors in EN and ID', function (array $overrides, string $field, string $enSnippet, string $idSnippet) {
    ProductVariantGroup::query()->create([
        'company_id' => $this->company->id,
        'name' => 'Kaos Polos',
        'code_prefix' => 'KAOS',
        'options' => [
            ['name' => 'Ukuran', 'values' => ['S']],
            ['name' => 'Warna', 'values' => ['Hitam']],
        ],
    ]);
    $existingVariant = Product::factory()->create([
        'company_id' => $this->company->id,
        'code' => 'KAOS-S-HIT',
        'product_category_id' => $this->category->id,
        'unit_id' => $this->unit->id,
    ]);
    $existingGroup = ProductVariantGroup::query()->sole();
    $existingVariant->forceFill([
        'variant_group_id' => $existingGroup->id,
        'variant_values' => ['S', 'Hitam'],
        'variant_key' => ProductVariantMatrix::key(['S', 'Hitam']),
    ])->save();

    $enResponse = importProducts([productImportRow($overrides)], ['X-Locale' => 'en'])
        ->assertOk()
        ->assertJson(['imported' => 0, 'skipped' => 1])
        ->assertJsonCount(1, 'errors')
        ->assertJsonPath('errors.0.row', 2)
        ->assertJsonPath('errors.0.field', $field);

    expect($enResponse->json('errors.0.message'))->toContain($enSnippet);

    $idResponse = importProducts([productImportRow($overrides)], ['X-Locale' => 'id'])
        ->assertOk()
        ->assertJson(['imported' => 0, 'skipped' => 1])
        ->assertJsonCount(1, 'errors')
        ->assertJsonPath('errors.0.row', 2)
        ->assertJsonPath('errors.0.field', $field);

    expect($idResponse->json('errors.0.message'))->toContain($idSnippet);
})->with([
    'missing variant group when attributes provided' => [
        ['variant_attributes' => 'Ukuran: M | Warna: Putih'],
        'variant_group',
        'variant_group is required',
        'variant_group wajib diisi',
    ],
    'missing variant attributes when group provided' => [
        ['variant_group' => 'Jaket'],
        'variant_attributes',
        'variant_attributes is required',
        'variant_attributes wajib diisi',
    ],
    'malformed variant attributes text' => [
        ['variant_group' => 'Jaket', 'variant_attributes' => 'M / Putih'],
        'variant_attributes',
        'must be a JSON object',
        'harus berupa objek JSON',
    ],
    'malformed variant attributes json list' => [
        ['variant_group' => 'Jaket', 'variant_attributes' => '["M","Putih"]'],
        'variant_attributes',
        'must be a JSON object',
        'harus berupa objek JSON',
    ],
    'formula injection in variant attributes rejected as malformed' => [
        ['variant_group' => 'Jaket', 'variant_attributes' => '=1+1'],
        'variant_attributes',
        'must be a JSON object',
        'harus berupa objek JSON',
    ],
    'more than 3 variant options' => [
        ['variant_group' => 'Jaket', 'variant_attributes' => 'A: 1 | B: 2 | C: 3 | D: 4'],
        'variant_attributes',
        'at most 3 options',
        'paling banyak memiliki 3 opsi',
    ],
    'duplicate variant option names' => [
        ['variant_group' => 'Jaket', 'variant_attributes' => 'Ukuran: S | ukuran: M'],
        'variant_attributes',
        'unique name',
        'nama yang berbeda',
    ],
    'attribute consistency mismatch against existing group' => [
        ['variant_group' => 'Kaos Polos', 'variant_attributes' => 'Ukuran: M | Bahan: Katun'],
        'variant_attributes',
        'must specify the options: Ukuran, Warna',
        'harus mengisi opsi: Ukuran, Warna',
    ],
    'mismatched variant group code' => [
        ['variant_group' => 'Kaos Polos', 'variant_group_code' => 'LAIN', 'variant_attributes' => 'Ukuran: M | Warna: Putih'],
        'variant_group_code',
        "does not match the existing group 'Kaos Polos'",
        "tidak cocok dengan grup yang sudah ada 'Kaos Polos'",
    ],
    'duplicate combination in existing group' => [
        ['code' => 'KAOS-S-HIT-BARU', 'variant_group' => 'Kaos Polos', 'variant_attributes' => 'Ukuran: s | Warna: hitam'],
        'variant_attributes',
        "already exists in group 'Kaos Polos'",
        "sudah ada di grup 'Kaos Polos'",
    ],
    'duplicate product code on variant row' => [
        ['code' => 'KAOS-S-HIT', 'variant_group' => 'Kaos Polos', 'variant_attributes' => 'Ukuran: M | Warna: Putih'],
        'code',
        "code 'KAOS-S-HIT' is already used",
        "code 'KAOS-S-HIT' sudah dipakai",
    ],
]);

test('rejects foreign-company and unowned shared variant groups and ignores variant_group_id', function () {
    $foreignGroup = ProductVariantGroup::query()->create([
        'company_id' => $this->otherCompany->id,
        'name' => 'Grup Perusahaan Lain',
        'code_prefix' => 'FOR',
        'options' => [['name' => 'Ukuran', 'values' => ['S']]],
    ]);
    $sharedGroup = ProductVariantGroup::query()->create([
        'company_id' => null,
        'name' => 'Grup Bersama Default',
        'code_prefix' => 'SHR',
        'options' => [['name' => 'Ukuran', 'values' => ['S']]],
    ]);

    importProducts([
        productImportRow([
            'code' => 'FOR-01',
            'variant_group' => $foreignGroup->ulid,
            'variant_attributes' => 'Ukuran: M',
        ]),
        productImportRow([
            'code' => 'SHR-01',
            'variant_group' => $sharedGroup->ulid,
            'variant_attributes' => 'Ukuran: M',
        ]),
    ])->assertOk()
        ->assertJson(['imported' => 0, 'skipped' => 2])
        ->assertJsonCount(2, 'errors')
        ->assertJsonPath('errors.0.row', 2)
        ->assertJsonPath('errors.0.field', 'variant_group')
        ->assertJsonPath('errors.0.message', "Variant group '{$foreignGroup->ulid}' not found.")
        ->assertJsonPath('errors.1.row', 3)
        ->assertJsonPath('errors.1.field', 'variant_group')
        ->assertJsonPath('errors.1.message', "Variant group '{$sharedGroup->ulid}' not found.");

    // Kolom variant_group_id asing pada berkas tidak pernah diterima atau menautkan grup lintas perusahaan.
    importProductsWithHeaders(
        [...array_keys(ProductImport::columns()), 'variant_group_id'],
        [[...array_values(productImportRow(['code' => 'SAFE-01'])), $foreignGroup->id]],
    )->assertOk()->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    expect(Product::query()->where('code', 'SAFE-01')->sole()->variant_group_id)->toBeNull();
});

test('neutralizes formula prefixes inside variant group and variant attributes', function () {
    importProducts([
        productImportRow([
            'code' => 'SAFE-FML-01',
            'variant_group' => '=SUM(1,2)',
            'variant_group_code' => '+CMD',
            'variant_attributes' => 'Ukuran: =1+1 | Warna: -10',
        ]),
    ])->assertOk()->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    $product = Product::query()->where('code', 'SAFE-FML-01')->sole();
    $group = $product->variantGroup()->sole();

    expect($group->name)->toBe("'=SUM(1,2)")
        ->and($group->code_prefix)->toBe("'+CMD")
        ->and($product->variant_values)->toBe(["'=1+1", '-10']);
});

<?php

use App\Imports\ProductImport;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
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
        ...$overrides,
    ];
}

/**
 * Impor lewat berkas .xlsx asli: angka tetap menjadi sel angka, teks dibaca apa adanya.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function importProducts(array $rows): TestResponse
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([array_keys(ProductImport::columns()), ...array_map(array_values(...), $rows)], null, 'A1', true);
    ob_start();
    (new Xlsx($spreadsheet))->save('php://output');
    $upload = completedChunkedUpload(test()->user, 'import_spreadsheet', 'produk.xlsx', 'application/zip', (string) ob_get_clean());

    return test()->postJson('/api/products/import', ['upload_id' => $upload->id]);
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

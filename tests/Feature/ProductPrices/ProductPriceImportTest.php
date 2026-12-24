<?php

use App\Imports\ProductPriceImport;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerCategory;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class)->group('product-prices');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    $this->otherCompany = Company::factory()->create(['is_default' => true]);
    $this->company = Company::factory()->create();
    $this->user = createCompanyUser($this->company, ['product_price', 'product_price.create']);
    Sanctum::actingAs($this->user, ['*']);

    $this->branch = Branch::factory()->create(['name' => 'Cabang Bandung', 'company_id' => $this->company->id]);
    $this->category = CustomerCategory::factory()->create(['name' => 'Grosir']);
    $this->product = Product::factory()->create(['company_id' => $this->company->id, 'branch_id' => null, 'code' => 'PRD-0001']);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function priceImportRow(array $overrides = []): array
{
    return [
        'product_code' => 'PRD-0001',
        'customer_category' => 'Grosir',
        'branch' => 'Cabang Bandung',
        'price' => 52500.5,
        'min_qty' => 10,
        'priority' => 5,
        'effective_from' => '2026-01-15',
        'effective_until' => '2026-06-30',
        'is_tax_inclusive' => 'yes',
        'is_active' => 'yes',
        ...$overrides,
    ];
}

/**
 * Impor lewat berkas .xlsx asli: angka tetap menjadi sel angka, teks dibaca apa adanya.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function importPrices(array $rows, ?User $user = null): TestResponse
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([array_keys(ProductPriceImport::columns()), ...array_map(array_values(...), $rows)], null, 'A1', true);
    ob_start();
    (new Xlsx($spreadsheet))->save('php://output');
    $upload = completedChunkedUpload($user ?? test()->user, 'import_spreadsheet', 'harga.xlsx', 'application/zip', (string) ob_get_clean());

    return test()->postJson('/api/product-prices/import', ['upload_id' => $upload->id]);
}

test('imports prices from an xlsx file into the active company', function () {
    importPrices([
        // 46037 = nomor seri sel tanggal Excel untuk 2026-01-15; TRUE/FALSE = sel boolean Excel.
        priceImportRow(['effective_from' => 46037, 'is_tax_inclusive' => true, 'is_active' => false]),
        priceImportRow([
            'customer_category' => null,
            'branch' => null,
            'min_qty' => null,
            'priority' => null,
            'effective_until' => null,
            'is_tax_inclusive' => null,
            'is_active' => null,
        ]),
    ])->assertOk()->assertExactJson(['imported' => 2, 'skipped' => 0, 'errors' => []]);

    $this->assertDatabaseHas('product_prices', [
        'company_id' => $this->company->id,
        'product_id' => $this->product->id,
        'customer_category_id' => $this->category->id,
        'branch_id' => $this->branch->id,
        'price' => '52500.50',
        'min_qty' => '10.00',
        'priority' => 5,
        'currency' => 'IDR',
        'effective_from' => '2026-01-15',
        'effective_until' => '2026-06-30',
        'is_tax_inclusive' => true,
        'is_active' => false,
    ]);
    $this->assertDatabaseHas('product_prices', [
        'company_id' => $this->company->id,
        'product_id' => $this->product->id,
        'customer_category_id' => null,
        'branch_id' => null,
        'min_qty' => '1.00',
        'priority' => 0,
        'effective_until' => null,
        'is_tax_inclusive' => false,
        'is_active' => true,
    ]);

    $this->getJson("/api/product-prices/resolve?product_id={$this->product->id}&transaction_date=2026-02-01")
        ->assertOk()
        ->assertJsonPath('data.unit_price', '52500.50')
        ->assertJsonPath('data.price_source', 'price_list');
});

test('imports prices from a csv file', function () {
    $csv = implode("\n", [
        implode(',', array_keys(ProductPriceImport::columns())),
        implode(',', priceImportRow()),
        // Baris kosong seperti yang ditulis Excel; nomor baris sesudahnya tidak bergeser.
        str_repeat(',', count(ProductPriceImport::columns()) - 1),
        implode(',', priceImportRow(['product_code' => 'PRD-9999'])),
    ]);
    $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'harga.csv', 'text/plain', $csv);

    $this->postJson('/api/product-prices/import', ['upload_id' => $upload->id])
        ->assertOk()
        ->assertExactJson(['imported' => 1, 'skipped' => 1, 'errors' => [
            ['row' => 4, 'field' => 'product_code', 'message' => "Product 'PRD-9999' not found."],
        ]]);

    expect(ProductPrice::query()->sole()->effective_from->toDateString())->toBe('2026-01-15');
});

test('downloads a blank xlsx template with the import columns', function () {
    $response = $this->get('/api/product-prices/import/template')->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'price-template-');

    try {
        file_put_contents($path, $response->getContent());
        $spreadsheet = IOFactory::load($path);
    } finally {
        @unlink($path);
    }

    $sheet = $spreadsheet->getActiveSheet();
    $columnFormat = fn (string $column): string => $spreadsheet
        ->getCellXfByIndex((int) $sheet->getColumnDimension($column)->getXfIndex())->getNumberFormat()->getFormatCode();

    expect($sheet->toArray())->toBe([array_keys(ProductPriceImport::columns())])
        ->and($columnFormat('A'))->toBe('@')
        // Kolom tanggal tidak berformat teks, supaya Excel menyimpan sel tanggal.
        ->and($columnFormat('G'))->toBe('General')
        ->and($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="product-prices-import-template.xlsx"');
});

test('an invalid row is skipped and reported on its column', function (array $overrides, string $field) {
    $response = importPrices([priceImportRow($overrides), priceImportRow(['min_qty' => 99])])
        ->assertOk()
        ->assertJson(['imported' => 1, 'skipped' => 1])
        ->assertJsonCount(1, 'errors')
        ->assertJsonPath('errors.0.row', 2)
        ->assertJsonPath('errors.0.field', $field);

    expect($response->json('errors.0.message'))->not->toContain('SQLSTATE')->not->toContain('import_rows.')
        ->and(ProductPrice::query()->sole()->min_qty)->toBe('99.00');
})->with([
    'missing product' => [['product_code' => null], 'product_code'],
    'unknown product' => [['product_code' => 'PRD-9999'], 'product_code'],
    'unknown category' => [['customer_category' => 'Eceran'], 'customer_category'],
    'unknown branch' => [['branch' => 'Cabang Surabaya'], 'branch'],
    'missing price' => [['price' => null], 'price'],
    'price is text' => [['price' => 'Rp 52.500'], 'price'],
    'price is zero' => [['price' => 0], 'price'],
    'price is negative' => [['price' => -1], 'price'],
    'price does not fit the column' => [['price' => 1e15], 'price'],
    'minimum quantity is zero' => [['min_qty' => 0], 'min_qty'],
    'priority is negative' => [['priority' => -1], 'priority'],
    'missing start date' => [['effective_from' => null], 'effective_from'],
    'start date does not exist' => [['effective_from' => '2026-02-30', 'effective_until' => null], 'effective_from'],
    'start date is ambiguous' => [['effective_from' => '01/02/2026', 'effective_until' => null], 'effective_from'],
    'start date is a year' => [['effective_from' => 2026, 'effective_until' => null], 'effective_from'],
    'end date is before the start date' => [['effective_until' => '2026-01-14'], 'effective_until'],
    'unknown active flag' => [['is_active' => 'aktif'], 'is_active'],
]);

test('a product or branch of another company cannot be referenced', function () {
    Product::factory()->create(['company_id' => $this->otherCompany->id, 'branch_id' => null, 'code' => 'PRD-ASING']);
    Branch::factory()->create(['company_id' => $this->otherCompany->id, 'name' => 'Cabang Medan']);

    importPrices([priceImportRow(['product_code' => 'PRD-ASING']), priceImportRow(['branch' => 'Cabang Medan'])])
        ->assertOk()
        ->assertExactJson(['imported' => 0, 'skipped' => 2, 'errors' => [
            ['row' => 2, 'field' => 'product_code', 'message' => "Product 'PRD-ASING' not found."],
            ['row' => 3, 'field' => 'branch', 'message' => "Branch 'Cabang Medan' not found."],
        ]]);

    expect(ProductPrice::query()->exists())->toBeFalse();
});

test('a shared product can be priced, but the company product with the same code wins', function () {
    $shared = Product::factory()->count(2)->sequence(['code' => 'JASA-01'], ['code' => 'PRD-0001'])->create(['branch_id' => null]);
    Product::query()->whereKey($shared->modelKeys())->update(['company_id' => null]);

    importPrices([priceImportRow(['product_code' => 'JASA-01']), priceImportRow()])
        ->assertOk()->assertJson(['imported' => 2, 'errors' => []]);

    expect(ProductPrice::query()->orderBy('id')->pluck('product_id')->all())->toBe([$shared[0]->id, $this->product->id])
        ->and(ProductPrice::query()->pluck('company_id')->unique()->all())->toBe([$this->company->id]);
});

test('duplicate prices are rejected without overwriting', function () {
    $key = ['product_id' => $this->product->id, 'customer_category_id' => null, 'branch_id' => null, 'effective_from' => '2026-01-15', 'effective_until' => null];
    $existing = ProductPrice::factory()->create([...$key, 'company_id' => $this->company->id, 'price' => '40000.00']);
    $foreign = ProductPrice::factory()->create([...$key, 'company_id' => $this->otherCompany->id, 'effective_from' => '2026-03-01', 'price' => '1.00']);
    $global = ['customer_category' => null, 'branch' => null, 'min_qty' => null, 'priority' => null];

    importPrices([
        priceImportRow(),
        // Kunci yang sama walau tanggalnya ditulis sebagai sel tanggal dan harganya berbeda.
        priceImportRow(['effective_from' => 46037, 'price' => 1000]),
        priceImportRow($global),
        // Salah satu bagian kunci berbeda = harga baru.
        priceImportRow(['min_qty' => 20]),
        priceImportRow(['priority' => 6]),
        priceImportRow(['branch' => null]),
        priceImportRow(['customer_category' => null]),
        priceImportRow([...$global, 'effective_from' => '2026-03-01']),
    ])->assertOk()->assertExactJson(['imported' => 6, 'skipped' => 2, 'errors' => [
        [
            'row' => 3,
            'field' => 'product_code',
            'message' => "An earlier row of this file has a price for 'PRD-0001' with the same category, branch, minimum quantity, priority, and start date.",
        ],
        [
            'row' => 4,
            'field' => 'product_code',
            'message' => "Product 'PRD-0001' already has a price with the same category, branch, minimum quantity, priority, and start date.",
        ],
    ]]);

    expect($existing->fresh()->price)->toBe('40000.00')
        ->and($foreign->fresh()->price)->toBe('1.00')
        ->and(ProductPrice::query()->count())->toBe(8);
});

test('a user of one branch can only import prices for that branch', function () {
    $user = createCompanyUser($this->company, ['product_price', 'product_price.create']);
    $user->employee->employments()->update(['branch_id' => $this->branch->id]);
    Sanctum::actingAs($user->fresh(), ['*']);
    Branch::factory()->create(['name' => 'Cabang Bogor', 'company_id' => $this->company->id]);

    importPrices([priceImportRow(), priceImportRow(['branch' => null]), priceImportRow(['branch' => 'Cabang Bogor'])], $user)
        ->assertOk()
        ->assertExactJson(['imported' => 1, 'skipped' => 2, 'errors' => [
            ['row' => 3, 'field' => 'branch', 'message' => 'You can only import prices for your own branch.'],
            ['row' => 4, 'field' => 'branch', 'message' => 'You can only import prices for your own branch.'],
        ]]);

    expect(ProductPrice::query()->sole()->branch_id)->toBe($this->branch->id);
});

test('row errors follow the request locale', function () {
    $this->withHeader('X-Locale', 'id');

    importPrices([
        priceImportRow(),
        priceImportRow(),
        priceImportRow(['product_code' => 'PRD-9999']),
        priceImportRow(['is_active' => 'aktif']),
        priceImportRow(['price' => null]),
    ])->assertOk()
        ->assertJsonPath('errors.0.message', "Baris sebelumnya dalam berkas ini sudah memuat harga 'PRD-0001' dengan kategori, cabang, jumlah minimum, prioritas, dan tanggal mulai yang sama.")
        ->assertJsonPath('errors.1.message', "Produk 'PRD-9999' tidak ditemukan.")
        ->assertJsonPath('errors.2.message', 'is_active harus salah satu dari: yes, no.')
        ->assertJsonPath('errors.3.message', 'Kolom price wajib diisi.');
});

test('import only accepts an unused upload token', function () {
    $import = fn (array $payload) => $this->postJson('/api/product-prices/import', $payload);

    foreach ([
        [],
        ['upload_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0'],
        ['file' => UploadedFile::fake()->create('harga.xlsx', 10)],
        ['upload_id' => completedChunkedUpload($this->user, 'company_logo', 'harga.csv', 'text/plain', 'x')->id],
        ['upload_id' => completedChunkedUpload(User::factory()->create(), 'import_spreadsheet', 'harga.csv', 'text/plain', 'x')->id],
    ] as $payload) {
        $import($payload)->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);
    }

    $csv = implode(',', array_keys(ProductPriceImport::columns()));
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'harga.csv', 'text/plain', $csv)->id;
    $import(['upload_id' => $token])->assertOk()->assertExactJson(['imported' => 0, 'skipped' => 0, 'errors' => []]);
    $import(['upload_id' => $token])->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);
});

test('import and template need the create permission', function () {
    $viewer = createCompanyUser($this->company, ['product_price']);
    Sanctum::actingAs($viewer, ['*']);

    importPrices([priceImportRow()], $viewer)->assertForbidden();
    $this->getJson('/api/product-prices/import/template')->assertForbidden();
});

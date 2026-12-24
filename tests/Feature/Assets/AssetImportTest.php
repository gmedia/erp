<?php

use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetLocation;
use App\Models\AssetModel;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class)->group('assets');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    // Create user with necessary permissions
    $this->user = createTestUserWithPermissions(['asset', 'asset.create']);
    Sanctum::actingAs($this->user, ['*']);

    $this->category = AssetCategory::factory()->create(['name' => 'IT Equipment']);
    $this->model = AssetModel::factory()->create([
        'model_name' => 'MacBook Pro',
        'asset_category_id' => $this->category->id,
    ]);
    $this->branch = Branch::factory()->create(['name' => 'Head Office']);
    $this->location = AssetLocation::factory()->create(['name' => 'Room 101', 'branch_id' => $this->branch->id]);
    $this->department = Department::factory()->create(['name' => 'IT Support']);
    $this->employee = Employee::factory()->create(['name' => 'John Doe']);
    $this->supplier = Supplier::factory()->create(['name' => 'Apple Store']);

    $this->csvHeader = implode('', [
        'asset_code,name,asset_category,asset_model,branch,location,department,employee,supplier,',
        'serial_number,barcode,purchase_date,purchase_cost,currency,warranty_end_date,status,condition,notes',
    ]);

    $this->csvRowValid = implode('', [
        'AST-001,Laptop Mac,IT Equipment,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
        'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,Good condition',
    ]);
});

/**
 * Impor lewat chunk upload: CSV dijadikan token completed milik pengguna, lalu dikirim sebagai upload_id.
 */
function assetImportToken(User $owner, string $name, string $csvContent): string
{
    return completedChunkedUpload($owner, 'import_spreadsheet', $name, 'text/plain', $csvContent)->id;
}

test('can import assets from csv file', function () {
    // Header + 1 row
    $csvContent = implode("\n", [
        $this->csvHeader,
        $this->csvRowValid,
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 0,
            'errors' => [],
        ]);

    $this->assertDatabaseHas('assets', [
        'asset_code' => 'AST-001',
        'name' => 'Laptop Mac',
        'asset_category_id' => $this->category->id,
        'asset_model_id' => $this->model->id,
        'branch_id' => $this->branch->id,
        'status' => 'active',
        'condition' => 'good',
    ]);
})->group('assets');

test('returns validation errors for invalid rows', function () {
    $csvContent = implode("\n", [
        $this->csvHeader,
        str_replace('AST-001', 'AST-002', $this->csvRowValid),
        implode('', [
            ',No Code,IT Equipment,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
            'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,Good condition',
        ]),
        implode('', [
            'AST-004,Invalid Status,IT Equipment,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
            'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,invalid_status,good,Good condition',
        ]),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_invalid.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 2,
        ]);

    $this->assertCount(2, $response->json('errors'));

    $errors = collect($response->json('errors'));
    $this->assertTrue($errors->contains(fn ($e) => $e['row'] == 3 && $e['field'] == 'Validation'));
    $this->assertTrue($errors->contains(fn ($e) => $e['row'] == 4 && $e['field'] == 'Validation'));
})->group('assets');

test('returns errors for unknown foreign keys', function () {
    $csvContent = implode("\n", [
        $this->csvHeader,
        implode('', [
            'AST-005,Laptop Mac,Unknown Category,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
            'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,Good condition',
        ]),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_fk.csv', $csvContent),
    ]);

    $response->assertStatus(200);
    $errors = collect($response->json('errors'));

    $this->assertTrue($errors->contains(
        fn ($e) => $e['field'] == 'asset_category' && str_contains($e['message'], 'not found')
    ));
})->group('assets');

test('upserts existing asset by asset code', function () {
    Asset::factory()->create([
        'asset_code' => 'AST-EXIST',
        'name' => 'Old Name',
        'status' => 'draft',
    ]);

    $csvContent = implode("\n", [
        $this->csvHeader,
        implode('', [
            'AST-EXIST,New Name,IT Equipment,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
            'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,Good condition',
        ]),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_upsert.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'errors' => [],
        ]);

    $this->assertDatabaseHas('assets', [
        'asset_code' => 'AST-EXIST',
        'name' => 'New Name',
        'status' => 'active',
    ]);
})->group('assets');

test('reports duplicate asset code within one file instead of overwriting', function () {
    $csvContent = implode("\n", [
        $this->csvHeader,
        $this->csvRowValid,
        str_replace('Laptop Mac', 'Second Laptop', $this->csvRowValid),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_dup.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 1,
        ]);

    $errors = collect($response->json('errors'));
    expect($errors)->toHaveCount(1);
    expect($errors->first())->toMatchArray(['row' => 3, 'field' => 'Duplicate']);

    $this->assertDatabaseHas('assets', [
        'asset_code' => 'AST-001',
        'name' => 'Laptop Mac',
    ]);
})->group('assets');

test('rejects a legacy multipart file without upload_id', function () {
    $response = $this->postJson('/api/assets/import', [
        'file' => UploadedFile::fake()->create('document.pdf', 100),
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['upload_id']);
})->group('assets');

test('rejects rows with unsupported currency', function () {
    $csvContent = implode("\n", [
        $this->csvHeader,
        str_replace(',IDR,', ',USD,', $this->csvRowValid),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_usd.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 0,
            'skipped' => 1,
        ]);

    $errors = collect($response->json('errors'));
    expect($errors->contains(fn ($e) => $e['field'] === 'Validation'))->toBeTrue();
    $this->assertDatabaseMissing('assets', ['asset_code' => 'AST-001']);
})->group('assets');

test('import never touches an asset of another company that uses the same code', function () {
    $foreign = Asset::factory()->create(['asset_code' => 'AST-001', 'barcode' => 'BC123', 'name' => 'Laptop Perusahaan Lain']);
    $company = Company::factory()->create();
    Branch::factory()->create(['name' => 'Kantor Surabaya', 'company_id' => $company->id]);
    $user = createCompanyUser($company, ['asset', 'asset.create']);
    Sanctum::actingAs($user, ['*']);
    $import = fn (string $name) => $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($user, 'assets.csv', implode("\n", [
            $this->csvHeader,
            "AST-001,{$name},IT Equipment,MacBook Pro,Kantor Surabaya,,IT Support,,,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,",
        ])),
    ])->assertOk()->assertJson(['imported' => 1, 'errors' => []]);

    $import('Laptop Surabaya');
    $import('Laptop Surabaya Baru');

    expect($foreign->fresh()->only(['name', 'company_id']))->toBe(['name' => 'Laptop Perusahaan Lain', 'company_id' => $foreign->company_id])
        ->and(Asset::query()->where('asset_code', 'AST-001')->where('company_id', $company->id)->pluck('name')->all())->toBe(['Laptop Surabaya Baru'])
        ->and(Asset::query()->where('asset_code', 'AST-001')->count())->toBe(2);
});

/**
 * Impor satu baris valid ditambah kolom penyusutan. Tanpa kolom, berkasnya sama dengan templat lama.
 *
 * @param  array<string, string>  $columns
 */
function importAssetWithDepreciation(array $columns, string $assetCode = 'AST-001'): TestResponse
{
    $csvContent = implode("\n", [
        implode(',', [test()->csvHeader, ...array_keys($columns)]),
        implode(',', [str_replace('AST-001', $assetCode, test()->csvRowValid), ...array_values($columns)]),
    ]);

    return test()->postJson('/api/assets/import', [
        'upload_id' => assetImportToken(test()->user, 'assets.csv', $csvContent),
    ])->assertOk();
}

/**
 * @return array<string, mixed>
 */
function storedDepreciation(string $assetCode = 'AST-001'): array
{
    $asset = Asset::query()->where('asset_code', $assetCode)->firstOrFail();

    return [
        'method' => $asset->depreciation_method,
        'start' => $asset->depreciation_start_date?->toDateString(),
        'life' => $asset->useful_life_months,
        'salvage' => $asset->salvage_value,
        'expense' => $asset->depreciation_expense_account_id,
        'accumulated' => $asset->accumulated_depr_account_id,
    ];
}

/**
 * COA aktif dengan akun beban 53000 dan akun akumulasi 12200, plus akun yang tidak boleh dipilih impor.
 */
function seedDepreciationAccounts(): void
{
    $archived = CoaVersion::factory()->create(['status' => 'archived']);
    $active = CoaVersion::factory()->create(['status' => 'active']);
    $account = fn (CoaVersion $version, string $code, array $attributes = []): Account => Account::factory()->create([
        'coa_version_id' => $version->id,
        'code' => $code,
        ...$attributes,
    ]);

    // Kode sama di COA lama: impor harus memilih akun dari COA aktif.
    $account($archived, '53000');
    $account($archived, '53900');

    test()->expenseAccount = $account($active, '53000', ['type' => 'expense']);
    test()->accumulatedAccount = $account($active, '12200', ['type' => 'asset']);
    $account($active, '53100', ['is_active' => false]);
    $group = $account($active, '50000');
    $account($active, '50100', ['parent_id' => $group->id]);
}

/**
 * @return array<string, string>
 */
function depreciationColumns(): array
{
    return [
        'depreciation_method' => 'declining_balance',
        'depreciation_start_date' => '2023-02-01',
        'useful_life_months' => '48',
        'salvage_value' => '1500000.50',
        'depreciation_expense_account' => '53000',
        'accumulated_depr_account' => '12200',
    ];
}

test('imports the depreciation columns', function () {
    seedDepreciationAccounts();

    importAssetWithDepreciation(depreciationColumns())->assertJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    expect(storedDepreciation())->toBe([
        'method' => 'declining_balance',
        'start' => '2023-02-01',
        'life' => 48,
        'salvage' => '1500000.50',
        'expense' => $this->expenseAccount->id,
        'accumulated' => $this->accumulatedAccount->id,
    ]);
});

test('a template without depreciation columns still imports with the table defaults', function () {
    importAssetWithDepreciation([])->assertJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    expect(storedDepreciation())->toBe([
        'method' => 'straight_line',
        'start' => null,
        'life' => null,
        'salvage' => '0.00',
        'expense' => null,
        'accumulated' => null,
    ]);
});

test('re-importing keeps depreciation settings when the columns are missing or blank', function (array $columns) {
    seedDepreciationAccounts();
    importAssetWithDepreciation(depreciationColumns())->assertJson(['imported' => 1, 'errors' => []]);
    $before = storedDepreciation();

    importAssetWithDepreciation($columns)->assertJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    expect(storedDepreciation())->toBe($before);
})->with([
    'legacy template' => [[]],
    'blank cells' => [array_fill_keys([
        'depreciation_method',
        'depreciation_start_date',
        'useful_life_months',
        'salvage_value',
        'depreciation_expense_account',
        'accumulated_depr_account',
    ], '')],
]);

test('a zero in a depreciation column is saved, not treated as blank', function () {
    seedDepreciationAccounts();
    importAssetWithDepreciation(depreciationColumns());

    importAssetWithDepreciation(['useful_life_months' => '0', 'salvage_value' => '0'])->assertJson(['imported' => 1, 'errors' => []]);

    expect(storedDepreciation())->toMatchArray(['life' => 0, 'salvage' => '0.00', 'method' => 'declining_balance']);
});

test('rejects a row with an invalid depreciation value', function (string $column, string $value, string $errorField) {
    seedDepreciationAccounts();

    $response = importAssetWithDepreciation([...depreciationColumns(), $column => $value])
        ->assertJson(['imported' => 0, 'skipped' => 1])
        ->assertJsonCount(1, 'errors')
        ->assertJsonPath('errors.0.row', 2)
        ->assertJsonPath('errors.0.field', $errorField);

    expect($response->json('errors.0.message'))->not->toContain('SQLSTATE')
        ->and(Asset::query()->where('asset_code', 'AST-001')->exists())->toBeFalse();
})->with([
    'unknown method' => ['depreciation_method', 'sum_of_years', 'Validation'],
    'start date is not a date' => ['depreciation_start_date', 'bulan depan sekali', 'Validation'],
    'useful life is text' => ['useful_life_months', 'empat tahun', 'Validation'],
    'useful life is fractional' => ['useful_life_months', '12.5', 'Validation'],
    'useful life is negative' => ['useful_life_months', '-1', 'Validation'],
    'salvage value is negative' => ['salvage_value', '-1', 'Validation'],
    'unknown account' => ['depreciation_expense_account', '99999', 'depreciation_expense_account'],
    'inactive account' => ['depreciation_expense_account', '53100', 'depreciation_expense_account'],
    'group account' => ['depreciation_expense_account', '50000', 'depreciation_expense_account'],
    'account only in an old chart of accounts' => ['accumulated_depr_account', '53900', 'accumulated_depr_account'],
]);

/**
 * Impor satu baris lewat berkas .xlsx asli. Nilai DateTimeInterface ditulis sebagai sel tanggal Excel, sama seperti
 * tanggal yang diketik pengguna di Excel.
 *
 * @param  array<string, mixed>  $columns
 */
function importAssetWorkbook(array $columns): TestResponse
{
    $row = [...array_combine(explode(',', test()->csvHeader), explode(',', test()->csvRowValid)), ...$columns];
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();

    foreach (array_keys($row) as $index => $column) {
        $value = $row[$column];
        $sheet->setCellValue([$index + 1, 1], $column);
        $sheet->setCellValue([$index + 1, 2], $value instanceof DateTimeInterface ? ExcelDate::PHPToExcel($value) : $value);

        if ($value instanceof DateTimeInterface) {
            $sheet->getStyle([$index + 1, 2])->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        }
    }

    ob_start();
    (new Xlsx($spreadsheet))->save('php://output');
    $upload = completedChunkedUpload(test()->user, 'import_spreadsheet', 'aset.xlsx', 'application/zip', (string) ob_get_clean());

    return test()->postJson('/api/assets/import', ['upload_id' => $upload->id])->assertOk();
}

test('imports dates from an Excel workbook', function (mixed $purchase, mixed $warranty, mixed $start) {
    importAssetWorkbook([
        'purchase_date' => $purchase,
        'warranty_end_date' => $warranty,
        'depreciation_start_date' => $start,
    ])->assertJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    $asset = Asset::query()->where('asset_code', 'AST-001')->firstOrFail();

    expect($asset->purchase_date->toDateString())->toBe('2026-01-15')
        ->and($asset->warranty_end_date?->toDateString())->toBe('2028-02-29')
        ->and($asset->depreciation_start_date?->toDateString())->toBe('2026-02-01');
})->with([
    'date cells' => fn (): array => [new DateTime('2026-01-15'), new DateTime('2028-02-29'), new DateTime('2026-02-01')],
    'date cells with a time' => fn (): array => [new DateTime('2026-01-15 08:30'), new DateTime('2028-02-29 12:00'), new DateTime('2026-02-01 23:59:59')],
    'YYYY-MM-DD text' => ['2026-01-15', '2028-02-29', '2026-02-01'],
    'other date text' => ['2026/01/15', '29-02-2028', '1 February 2026'],
]);

test('leaves blank optional dates empty', function () {
    importAssetWorkbook(['purchase_date' => new DateTime('2026-01-15'), 'warranty_end_date' => null, 'depreciation_start_date' => null])
        ->assertJson(['imported' => 1, 'errors' => []]);

    expect(Asset::query()->where('asset_code', 'AST-001')->firstOrFail())
        ->warranty_end_date->toBeNull()
        ->depreciation_start_date->toBeNull();
});

test('rejects a cell that is not a date instead of saving a wrong one', function (string $column, mixed $value) {
    importAssetWorkbook([$column => $value])
        ->assertJson(['imported' => 0, 'skipped' => 1, 'errors' => [[
            'row' => 2,
            'field' => 'Validation',
            'message' => __('assets.import_invalid_date', ['column' => $column, 'value' => $value]),
        ]]])
        ->assertJsonCount(1, 'errors');

    expect(Asset::query()->where('asset_code', 'AST-001')->exists())->toBeFalse();
})->with(['purchase_date', 'warranty_end_date', 'depreciation_start_date'])->with([
    'text' => 'bulan depan sekali',
    'day that does not exist' => '2026-02-30',
    // Sebagai nomor seri, 2026 berarti 18 Juli 1905.
    'year only' => 2026,
    // Eloquent membaca angka sebagai detik sejak 1970.
    'digits without separators' => 20260115,
    'zero' => 0,
    'negative number' => -5,
]);

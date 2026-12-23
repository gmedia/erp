<?php

use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDepreciationLine;
use App\Models\AssetDepreciationRun;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Aset di berkas ini selalu dibuat lewat API atau impor Excel (#1950). AssetFactory mengisi `book_value` sendiri,
 * sehingga aset dari factory tetap disusutkan walau jalur aslinya rusak.
 */
uses(RefreshDatabase::class)->group('asset-depreciation-runs');

/**
 * Aset Rp12.000.000 berumur 48 bulan lewat `POST /api/assets`.
 *
 * @param  array<string, mixed>  $overrides
 */
function nadCreateAsset(array $overrides = []): Asset
{
    $response = postJson('/api/assets', [
        'asset_code' => 'FA-2026-' . fake()->unique()->numerify('####'),
        'name' => 'Mesin Fotokopi Kantor',
        'asset_category_id' => test()->category->id,
        'branch_id' => test()->branch->id,
        'purchase_date' => '2026-01-01',
        'purchase_cost' => 12000000,
        'currency' => 'IDR',
        'status' => 'active',
        ...nadDepreciationFields(),
        ...$overrides,
    ])->assertCreated();

    return Asset::query()->findOrFail($response->json('data.id'));
}

/**
 * @return array<string, mixed>
 */
function nadDepreciationFields(string $method = 'straight_line'): array
{
    return [
        'depreciation_method' => $method,
        'depreciation_start_date' => '2026-01-01',
        'useful_life_months' => 48,
        'salvage_value' => 0,
        'depreciation_expense_account_id' => test()->expenseAccount->id,
        'accumulated_depr_account_id' => test()->accumulatedAccount->id,
    ];
}

/**
 * Impor satu baris lewat berkas .xlsx asli.
 *
 * @param  array<string, mixed>  $columns
 */
function nadImport(string $assetCode, int $purchaseCost, array $columns = []): TestResponse
{
    $row = [
        'asset_code' => $assetCode,
        'name' => 'Laptop Operasional 14 Inci',
        'asset_category' => test()->category->name,
        'branch' => test()->branch->name,
        'purchase_date' => '2026-01-01',
        'purchase_cost' => $purchaseCost,
        'currency' => 'IDR',
        'status' => 'active',
        ...$columns,
    ];
    $sheet = new class([array_keys($row), array_values($row)]) implements FromArray
    {
        /**
         * @param  array<int, array<int, mixed>>  $rows
         */
        public function __construct(private readonly array $rows) {}

        public function array(): array
        {
            return $this->rows;
        }
    };
    $upload = completedChunkedUpload(
        test()->user,
        'import_spreadsheet',
        'aset.xlsx',
        'application/zip',
        Excel::raw($sheet, ExcelFormat::XLSX),
    );

    return postJson('/api/assets/import', ['upload_id' => $upload->id])->assertOk();
}

function nadCalculate(int $month): TestResponse
{
    $start = Carbon::create(2026, $month, 1);

    return postJson('/api/asset-depreciation-runs/calculate', [
        'fiscal_year_id' => test()->fiscalYear->id,
        'period_start' => $start->toDateString(),
        'period_end' => $start->copy()->endOfMonth()->toDateString(),
    ]);
}

/**
 * Hitung lalu catat bulan 1 s.d. $months, dan kembalikan penyusutan aset itu per bulan.
 *
 * @return array<int, string>
 */
function nadPostMonths(Asset $asset, int $months): array
{
    for ($month = 1; $month <= $months; $month++) {
        $run = nadCalculate($month)->assertOk()->json('run');
        postJson("/api/asset-depreciation-runs/{$run['ulid']}/post")->assertOk();
    }

    return AssetDepreciationLine::query()->where('asset_id', $asset->id)->orderBy('id')->pluck('amount')->all();
}

/**
 * @return array{0: string, 1: string} akumulasi penyusutan dan nilai buku
 */
function nadRegister(Asset $asset): array
{
    $asset->refresh();

    return [$asset->accumulated_depreciation, $asset->book_value];
}

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    $this->user = createTestUserWithPermissions([
        'asset', 'asset.create', 'asset.edit', 'asset_depreciation_run', 'asset_depreciation_run.edit',
    ]);
    Sanctum::actingAs($this->user);

    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coaVersion = CoaVersion::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'status' => 'active']);
    $this->expenseAccount = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'code' => '53000', 'type' => 'expense']);
    $this->accumulatedAccount = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'code' => '12200', 'type' => 'asset']);
    $this->category = AssetCategory::factory()->create(['name' => 'Peralatan Kantor']);
    $this->branch = Branch::factory()->create(['name' => 'Kantor Pusat']);
});

test('aset dari API disusutkan sesuai metodenya dan bisa dicatat ke jurnal', function (string $method, array $amounts, array $register) {
    $asset = nadCreateAsset(nadDepreciationFields($method));
    expect($asset->book_value)->toBe('12000000.00');

    expect(nadPostMonths($asset, 3))->toBe($amounts)
        ->and(nadRegister($asset))->toBe($register);

    foreach (AssetDepreciationRun::query()->orderBy('period_start')->get() as $index => $run) {
        $journal = JournalEntry::query()->findOrFail($run->journal_entry_id);

        expect($journal->status)->toBe('posted')
            ->and($journal->lines()->where('account_id', $this->expenseAccount->id)->value('debit'))->toBe($amounts[$index])
            ->and($journal->lines()->where('account_id', $this->accumulatedAccount->id)->value('credit'))->toBe($amounts[$index]);
    }
})->with([
    // 12.000.000 / 48
    'garis lurus' => ['straight_line', ['250000.00', '250000.00', '250000.00'], ['750000.00', '11250000.00']],
    // Nilai buku awal bulan x 2/48: 12.000.000, lalu 11.500.000, lalu 11.020.833.
    'saldo menurun' => ['declining_balance', ['500000.00', '479167.00', '459201.00'], ['1438368.00', '10561632.00']],
]);

test('respons pembuatan aset sudah memuat nilai bukunya', function () {
    postJson('/api/assets', [
        'asset_code' => 'FA-2026-9001',
        'name' => 'Genset Cadangan',
        'asset_category_id' => $this->category->id,
        'branch_id' => $this->branch->id,
        'purchase_date' => '2026-01-01',
        'purchase_cost' => 12000000,
        'currency' => 'IDR',
        'status' => 'draft',
        'depreciation_method' => 'straight_line',
    ])->assertCreated()->assertJsonPath('data.book_value', '12000000.00');
});

test('aset dari impor Excel disusutkan sesuai metodenya dan bisa dicatat ke jurnal', function (string $method, string $amount, string $bookValue) {
    nadImport('FA-2026-0101', 12000000)->assertJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);
    $asset = Asset::query()->where('asset_code', 'FA-2026-0101')->firstOrFail();
    expect($asset->book_value)->toBe('12000000.00');

    // Templat lama tidak punya kolom penyusutan, jadi umur, metode, dan akunnya diisi lewat ubah aset.
    putJson("/api/assets/{$asset->ulid}", nadDepreciationFields($method))->assertOk();

    expect(nadPostMonths($asset, 1))->toBe([$amount])
        ->and(nadRegister($asset))->toBe([$amount, $bookValue])
        ->and(AssetDepreciationRun::query()->firstOrFail()->journal_entry_id)->not->toBeNull();
})->with([
    'garis lurus' => ['straight_line', '250000.00', '11750000.00'],
    'saldo menurun' => ['declining_balance', '500000.00', '11500000.00'],
]);

test('aset yang diimpor lengkap dengan kolom penyusutan langsung bisa disusutkan dan dicatat', function () {
    // Excel menyimpan kode akun sebagai angka, bukan teks.
    nadImport('FA-2026-0104', 12000000, [
        'depreciation_method' => 'declining_balance',
        'depreciation_start_date' => '2026-01-01',
        'useful_life_months' => 48,
        'salvage_value' => 1000000,
        'depreciation_expense_account' => 53000,
        'accumulated_depr_account' => 12200,
    ])->assertJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);
    $asset = Asset::query()->where('asset_code', 'FA-2026-0104')->firstOrFail();

    expect(nadPostMonths($asset, 1))->toBe(['500000.00'])
        ->and(nadRegister($asset))->toBe(['500000.00', '11500000.00']);
});

test('bulan terakhir umur aset menghabiskan sisa saldo menurun', function () {
    // Tarif 2/4 = 50%, sama dengan contoh Rp150.000.000 di Penjelasan Pasal 11 UU PPh.
    $asset = nadCreateAsset([
        'purchase_cost' => 150000000,
        'depreciation_method' => 'declining_balance',
        'useful_life_months' => 4,
    ]);

    // Bulan kelima tidak lagi disusutkan, jadi hanya ada empat baris.
    expect(nadPostMonths($asset, 4))->toBe(['75000000.00', '37500000.00', '18750000.00', '18750000.00'])
        ->and(nadRegister($asset))->toBe(['150000000.00', '0.00']);
    nadCalculate(5)->assertOk()->assertJsonPath('run.lines_count', 0);
});

test('nilai buku berhenti tepat di nilai residu', function (array $fields, array $amounts, array $register) {
    $asset = nadCreateAsset($fields);

    expect(nadPostMonths($asset, count($amounts)))->toBe($amounts)
        ->and(nadRegister($asset))->toBe($register);
    nadCalculate(count($amounts) + 1)->assertOk()->assertJsonPath('run.lines_count', 0);
})->with([
    'garis lurus' => [
        ['purchase_cost' => 12000000, 'salvage_value' => 3000000, 'useful_life_months' => 3],
        ['3000000.00', '3000000.00', '3000000.00'],
        ['9000000.00', '3000000.00'],
    ],
    // Bulan ketiga seharusnya 459.201, tetapi di atas nilai residu hanya tersisa 20.833.
    'saldo menurun' => [
        ['salvage_value' => 11000000, 'depreciation_method' => 'declining_balance'],
        ['500000.00', '479167.00', '20833.00'],
        ['1000000.00', '11000000.00'],
    ],
    'garis lurus dengan sen' => [
        ['purchase_cost' => 1000.75, 'salvage_value' => 100.25, 'useful_life_months' => 3],
        ['300.00', '300.00', '300.50'],
        ['900.50', '100.25'],
    ],
    'saldo menurun dengan sen' => [
        ['purchase_cost' => 1000.75, 'salvage_value' => 100.25, 'useful_life_months' => 3, 'depreciation_method' => 'declining_balance'],
        ['667.00', '223.00', '10.50'],
        ['900.50', '100.25'],
    ],
]);

test('nilai buku ikut berubah saat harga perolehan diubah', function () {
    $asset = nadCreateAsset();
    nadPostMonths($asset, 1);

    putJson("/api/assets/{$asset->ulid}", ['purchase_cost' => 15000000])
        ->assertOk()->assertJsonPath('data.book_value', '14750000.00');
    expect(nadRegister($asset))->toBe(['250000.00', '14750000.00']);

    putJson("/api/assets/{$asset->ulid}", ['name' => 'Mesin Fotokopi Lantai 2'])->assertOk();
    expect(nadRegister($asset))->toBe(['250000.00', '14750000.00']);
});

test('impor ulang dengan harga baru mempertahankan akumulasi penyusutan', function () {
    nadImport('FA-2026-0102', 12000000);
    $asset = Asset::query()->where('asset_code', 'FA-2026-0102')->firstOrFail();
    putJson("/api/assets/{$asset->ulid}", nadDepreciationFields())->assertOk();
    nadPostMonths($asset, 1);

    nadImport('FA-2026-0102', 13000000)->assertJson(['imported' => 1, 'errors' => []]);
    expect(nadRegister($asset))->toBe(['250000.00', '12750000.00']);
});

test('harga perolehan di bawah akumulasi penyusutan ditolak', function () {
    nadImport('FA-2026-0103', 12000000);
    $asset = Asset::query()->where('asset_code', 'FA-2026-0103')->firstOrFail();
    putJson("/api/assets/{$asset->ulid}", nadDepreciationFields())->assertOk();
    nadPostMonths($asset, 1);

    putJson("/api/assets/{$asset->ulid}", ['purchase_cost' => 249999, 'name' => 'Laptop Cadangan'])
        ->assertUnprocessable()->assertJsonValidationErrors('purchase_cost');
    $import = nadImport('FA-2026-0103', 249999)->assertJson(['imported' => 0, 'skipped' => 1]);
    expect($import->json('errors.0.message'))->toContain(__('assets.cost_below_accumulated_depreciation'))
        ->and(nadRegister($asset))->toBe(['250000.00', '11750000.00'])
        ->and($asset->name)->toBe('Laptop Operasional 14 Inci')
        ->and($asset->purchase_cost)->toBe('12000000.00');

    putJson("/api/assets/{$asset->ulid}", ['purchase_cost' => 250000])->assertOk();
    expect(nadRegister($asset))->toBe(['250000.00', '0.00']);
});

test('run yang dihitung sebelum harga diubah ditolak saat dicatat', function () {
    $asset = nadCreateAsset();
    $run = nadCalculate(1)->assertOk()->json('run');
    putJson("/api/assets/{$asset->ulid}", ['purchase_cost' => 24000000])->assertOk();

    postJson("/api/asset-depreciation-runs/{$run['ulid']}/post")
        ->assertUnprocessable()->assertJsonValidationErrors('lines');
    expect(nadRegister($asset))->toBe(['0.00', '24000000.00']);

    postJson("/api/asset-depreciation-runs/{$run['ulid']}/void")->assertOk();
    expect(nadPostMonths($asset, 1))->toBe(['500000.00'])
        ->and(nadRegister($asset))->toBe(['500000.00', '23500000.00']);
});

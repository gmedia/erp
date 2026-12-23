<?php

use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetDepreciationLine;
use App\Models\AssetDepreciationRun;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('asset-depreciation-runs');

const ADRCS_PERMISSIONS = ['asset_depreciation_run', 'asset_depreciation_run.edit'];

/**
 * Aset Rp12.000.000 berumur 48 bulan milik satu perusahaan: garis lurus Rp250.000 per bulan.
 */
function adrcsAsset(Company $company): Asset
{
    return Asset::factory()->create([
        'company_id' => $company->id,
        'branch_id' => Branch::factory()->create(['company_id' => $company->id])->id,
        'status' => 'active',
        'purchase_cost' => 12000000,
        'salvage_value' => 0,
        'useful_life_months' => 48,
        'depreciation_method' => 'straight_line',
        'depreciation_start_date' => '2026-01-01',
        'accumulated_depreciation' => 0,
        'book_value' => 12000000,
        'depreciation_expense_account_id' => test()->expenseAccount->id,
        'accumulated_depr_account_id' => test()->accumulatedAccount->id,
    ]);
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 */
function adrcsCalculate(int $month, array $payload = [], array $headers = []): TestResponse
{
    $start = Carbon::create(2026, $month, 1);

    return postJson('/api/asset-depreciation-runs/calculate', [
        'fiscal_year_id' => test()->fiscalYear->id,
        'period_start' => $start->toDateString(),
        'period_end' => $start->copy()->endOfMonth()->toDateString(),
        ...$payload,
    ], $headers);
}

/**
 * @param  array<string, string>  $headers
 * @return array<int, int>
 */
function adrcsListedIds(string $query = '', array $headers = []): array
{
    return collect(getJson('/api/asset-depreciation-runs?per_page=100' . $query, $headers)->assertOk()->json('data'))
        ->pluck('id')->sort()->values()->all();
}

/**
 * @return array<int, int>
 */
function adrcsAssetIds(int $runId): array
{
    return AssetDepreciationLine::query()->where('asset_depreciation_run_id', $runId)->pluck('asset_id')->all();
}

beforeEach(function () {
    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coaVersion = CoaVersion::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'status' => 'active']);
    $this->expenseAccount = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'code' => '53000', 'type' => 'expense']);
    $this->accumulatedAccount = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'code' => '12200', 'type' => 'asset']);

    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->assetA = adrcsAsset($this->companyA);
    $this->assetB = adrcsAsset($this->companyB);
    $this->userA = createCompanyUser($this->companyA, ADRCS_PERMISSIONS);
    $this->userB = createCompanyUser($this->companyB, ADRCS_PERMISSIONS);
});

test('dua perusahaan menghitung dan mencatat bulan yang sama tanpa saling menunggu', function () {
    Sanctum::actingAs($this->userA);
    $runA = adrcsCalculate(1)->assertOk()->json('run');

    // Run Januari perusahaan A belum dicatat, tetapi perusahaan B tetap bisa mencatat Januari dan lanjut ke Februari.
    Sanctum::actingAs($this->userB);
    $runB = adrcsCalculate(1)->assertOk()->json('run');
    postJson("/api/asset-depreciation-runs/{$runB['ulid']}/post")->assertOk()->assertJsonPath('run.status', 'posted');
    adrcsCalculate(2)->assertOk();

    // Di perusahaan A sendiri, run yang belum dicatat tetap menahan bulan berikutnya.
    Sanctum::actingAs($this->userA);
    adrcsCalculate(2)->assertUnprocessable()->assertJsonValidationErrors('period_start');
    postJson("/api/asset-depreciation-runs/{$runA['ulid']}/post")->assertOk()->assertJsonPath('run.status', 'posted');
    adrcsCalculate(2)->assertOk();

    foreach ([[$runA, $this->companyA, $this->assetA], [$runB, $this->companyB, $this->assetB]] as [$run, $company, $asset]) {
        $posted = AssetDepreciationRun::query()->findOrFail($run['id']);
        $journal = JournalEntry::query()->findOrFail($posted->journal_entry_id);

        expect($posted->company_id)->toBe($company->id)
            ->and(adrcsAssetIds($posted->id))->toBe([$asset->id])
            ->and($journal->company_id)->toBe($company->id)
            ->and($journal->status)->toBe('posted')
            ->and((float) $journal->lines()->sum('debit'))->toBe(250000.0)
            ->and($asset->fresh()->accumulated_depreciation)->toBe('250000.00')
            ->and($asset->fresh()->book_value)->toBe('11750000.00');
    }
});

test('periode yang sama tetap ditolak di dalam satu perusahaan', function () {
    Sanctum::actingAs($this->userA);
    $run = adrcsCalculate(1)->assertOk()->json('run');
    postJson("/api/asset-depreciation-runs/{$run['ulid']}/post")->assertOk();

    adrcsCalculate(1)->assertUnprocessable()->assertJsonValidationErrors('period_start');
    expect(AssetDepreciationRun::query()->count())->toBe(1);
});

test('daftar dan rincian hanya memuat run perusahaan aktif', function () {
    $runA = AssetDepreciationRun::factory()->create(['company_id' => $this->companyA->id, 'status' => 'calculated']);
    $runB = AssetDepreciationRun::factory()->create(['company_id' => $this->companyB->id, 'status' => 'calculated']);
    AssetDepreciationLine::factory()->create(['asset_depreciation_run_id' => $runA->id, 'asset_id' => $this->assetA->id]);
    AssetDepreciationLine::factory()->create(['asset_depreciation_run_id' => $runB->id, 'asset_id' => $this->assetB->id]);

    Sanctum::actingAs($this->userA);
    expect(adrcsListedIds())->toBe([$runA->id])
        ->and(adrcsListedIds('&status=calculated'))->toBe([$runA->id])
        ->and(adrcsListedIds('&id=' . $runB->id))->toBe([]);
    getJson("/api/asset-depreciation-runs/{$runA->ulid}/lines")->assertOk()->assertJsonPath('data.0.asset_id', $this->assetA->id);
    getJson("/api/asset-depreciation-runs/{$runB->ulid}/lines")
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    Sanctum::actingAs($this->userB);
    expect(adrcsListedIds())->toBe([$runB->id]);
});

test('pemegang view_all_companies bekerja di perusahaan yang dipilih saja', function () {
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];
    Sanctum::actingAs(createCompanyUser($this->companyA, [...ADRCS_PERMISSIONS, 'view_all_companies']));

    $run = adrcsCalculate(1, headers: $companyB)->assertOk()->json('run');
    expect(AssetDepreciationRun::query()->findOrFail($run['id'])->company_id)->toBe($this->companyB->id)
        ->and(adrcsAssetIds($run['id']))->toBe([$this->assetB->id])
        ->and(adrcsListedIds(headers: $companyB))->toBe([$run['id']])
        ->and(adrcsListedIds())->toBe([]);

    postJson("/api/asset-depreciation-runs/{$run['ulid']}/post")->assertForbidden();
    postJson("/api/asset-depreciation-runs/{$run['ulid']}/post", [], $companyB)->assertOk();
});

test('run perusahaan lain tidak bisa dicatat atau dibatalkan', function () {
    Sanctum::actingAs($this->userB);
    $run = adrcsCalculate(1)->assertOk()->json('run');
    $journals = JournalEntry::query()->count();

    Sanctum::actingAs($this->userA);
    foreach (['post', 'void'] as $action) {
        postJson("/api/asset-depreciation-runs/{$run['ulid']}/{$action}")
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(AssetDepreciationRun::query()->findOrFail($run['id'])->status)->toBe('calculated')
        ->and(JournalEntry::query()->count())->toBe($journals)
        ->and($this->assetB->fresh()->accumulated_depreciation)->toBe('0.00');

    Sanctum::actingAs($this->userB);
    postJson("/api/asset-depreciation-runs/{$run['ulid']}/void")->assertOk()->assertJsonPath('run.status', 'void');
});

test('run yang dibatalkan hanya dipakai ulang oleh perusahaannya sendiri', function () {
    Sanctum::actingAs($this->userA);
    $voided = adrcsCalculate(1)->assertOk()->json('run');
    postJson("/api/asset-depreciation-runs/{$voided['ulid']}/void")->assertOk();

    Sanctum::actingAs($this->userB);
    $runB = adrcsCalculate(1)->assertOk()->json('run');
    expect($runB['id'])->not->toBe($voided['id'])
        ->and(AssetDepreciationRun::query()->findOrFail($voided['id'])->status)->toBe('void')
        ->and(adrcsAssetIds($voided['id']))->toBe([$this->assetA->id]);

    Sanctum::actingAs($this->userA);
    adrcsCalculate(1)->assertOk()->assertJsonPath('run.id', $voided['id'])->assertJsonPath('run.status', 'calculated');
    expect(AssetDepreciationRun::query()->count())->toBe(2);
});

test('perusahaan lain pada payload hitung ditolak', function () {
    Sanctum::actingAs($this->userA);

    adrcsCalculate(1, ['company_id' => $this->companyB->id])
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    expect(AssetDepreciationRun::query()->count())->toBe(0);
});

test('aset lama tanpa company_id ikut perusahaan default', function () {
    Asset::query()->whereKey($this->assetB->id)->update(['company_id' => null]);

    Sanctum::actingAs($this->userB);
    $runB = adrcsCalculate(1)->assertOk()->json('run');
    Sanctum::actingAs($this->userA);
    $runA = adrcsCalculate(1)->assertOk()->json('run');

    expect(adrcsAssetIds($runB['id']))->toBe([])
        ->and(adrcsAssetIds($runA['id']))->toEqualCanonicalizing([$this->assetA->id, $this->assetB->id]);
});

test('perusahaan yang punya run penyusutan tidak bisa dihapus', function () {
    // Tanpa cabang dan aset, supaya hanya run kosong ini yang menahan penghapusan.
    $company = Company::factory()->create();
    Sanctum::actingAs(createCompanyUser($this->companyA, [...ADRCS_PERMISSIONS, 'view_all_companies', 'company', 'company.delete']));
    adrcsCalculate(1, headers: ['X-Company-Id' => (string) $company->id])->assertOk();

    deleteJson("/api/companies/{$company->ulid}")
        ->assertUnprocessable()->assertJsonPath('error_code', 'company.has_depreciation_runs');
    expect($company->fresh())->not->toBeNull();
});

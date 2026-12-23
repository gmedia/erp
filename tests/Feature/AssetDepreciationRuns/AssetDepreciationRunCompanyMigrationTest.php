<?php

use App\Models\Asset;
use App\Models\AssetDepreciationLine;
use App\Models\AssetDepreciationRun;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('asset-depreciation-runs');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

/**
 * Run lama untuk satu bulan 2026. Kunci unik lama tidak memuat perusahaan, jadi tiap run memakai bulan berbeda.
 *
 * @param  array<int, Company>  $assetOwners
 */
function adrcmRun(int $month, string $status, array $assetOwners, ?JournalEntry $journal = null): AssetDepreciationRun
{
    $start = Carbon::create(2026, $month, 1);
    $run = AssetDepreciationRun::factory()->create([
        'fiscal_year_id' => test()->fiscalYear->id,
        'period_start' => $start->toDateString(),
        'period_end' => $start->copy()->endOfMonth()->toDateString(),
        'status' => $status,
        'journal_entry_id' => $journal?->id,
    ]);

    foreach ($assetOwners as $owner) {
        AssetDepreciationLine::factory()->create([
            'asset_depreciation_run_id' => $run->id,
            'asset_id' => Asset::factory()->create([
                'company_id' => $owner->id,
                'branch_id' => Branch::factory()->create(['company_id' => $owner->id])->id,
                'status' => 'active',
                'purchase_cost' => 12000000,
                'salvage_value' => 0,
                'useful_life_months' => 48,
                'depreciation_start_date' => '2026-01-01',
                'book_value' => 12000000,
            ])->id,
        ]);
    }

    return $run;
}

/**
 * Status dan perusahaan run setelah migrasi.
 *
 * @return array{0: string, 1: int|null}
 */
function adrcmOwner(AssetDepreciationRun $run): array
{
    $row = DB::table('asset_depreciation_runs')->where('id', $run->id)->first(['status', 'company_id']);

    return [$row->status, $row->company_id];
}

test('run lama masuk ke perusahaan pemiliknya, run campuran dibatalkan, dan migrasi bisa dibolak-balik', function () {
    $migration = require database_path('migrations/2027_05_18_000100_add_company_id_to_asset_depreciation_runs.php');

    $companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $companyB = Company::factory()->create();
    $companyC = Company::factory()->create();
    $this->fiscalYear = FiscalYear::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $journalB = JournalEntry::factory()->create(['company_id' => $companyB->id, 'status' => 'posted']);

    // Sudah dicatat: perusahaan jurnal menang walau asetnya kini tercatat di perusahaan lain.
    $posted = adrcmRun(1, 'posted', [$companyA], $journalB);
    $singleOwner = adrcmRun(2, 'calculated', [$companyB, $companyB]);
    $mixed = adrcmRun(3, 'calculated', [$companyC, $companyB]);
    $mixedDraft = adrcmRun(4, 'draft', [$companyA, $companyB]);
    // Akumulasi asetnya sudah berubah, jadi run `posted` tidak boleh dibatalkan walau jurnalnya tidak tertaut.
    $mixedPosted = adrcmRun(5, 'posted', [$companyB, $companyC]);
    $voided = adrcmRun(6, 'void', [$companyC]);
    $empty = adrcmRun(7, 'calculated', []);

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('asset_depreciation_runs', 'company_id'))->toBeFalse()
        ->and(Schema::hasIndex('asset_depreciation_runs', 'asset_depr_runs_period_unique'))->toBeTrue()
        ->and(Schema::hasIndex('asset_depreciation_runs', 'asset_depr_runs_company_period_unique'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasIndex('asset_depreciation_runs', 'asset_depr_runs_period_unique'))->toBeFalse()
        ->and(Schema::hasIndex('asset_depreciation_runs', 'asset_depr_runs_company_period_unique'))->toBeTrue()
        ->and(Schema::hasIndex('asset_depreciation_runs', ['fiscal_year_id']))->toBeTrue()
        ->and(collect(Schema::getColumns('asset_depreciation_runs'))->firstWhere('name', 'company_id')['nullable'])->toBeFalse()
        ->and(adrcmOwner($posted))->toBe(['posted', $companyB->id])
        ->and(adrcmOwner($singleOwner))->toBe(['calculated', $companyB->id])
        ->and(adrcmOwner($mixed))->toBe(['void', $companyB->id])
        ->and(adrcmOwner($mixedDraft))->toBe(['void', $companyA->id])
        ->and(adrcmOwner($mixedPosted))->toBe(['posted', $companyB->id])
        ->and(adrcmOwner($voided))->toBe(['void', $companyC->id])
        ->and(adrcmOwner($empty))->toBe(['calculated', $companyA->id])
        ->and(AssetDepreciationLine::query()->where('asset_depreciation_run_id', $mixed->id)->count())->toBe(2);

    // Bulan yang campuran tadi bisa dihitung ulang oleh masing-masing perusahaan.
    AssetDepreciationRun::query()->whereKey($singleOwner->id)->update(['status' => 'void']);
    foreach ([$companyB, $companyC] as $company) {
        Sanctum::actingAs(createCompanyUser($company, ['asset_depreciation_run', 'asset_depreciation_run.edit']));
        $run = postJson('/api/asset-depreciation-runs/calculate', [
            'fiscal_year_id' => $this->fiscalYear->id,
            'period_start' => '2026-03-01',
            'period_end' => '2026-03-31',
        ])->assertOk()->json('run');

        expect(AssetDepreciationRun::query()->findOrFail($run['id'])->company_id)->toBe($company->id);
    }

    expect(fn () => AssetDepreciationRun::factory()->create([
        'company_id' => $companyC->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'period_start' => '2026-03-01',
        'period_end' => '2026-03-31',
    ]))->toThrow(QueryException::class);

    // Kunci lama tidak muat untuk dua perusahaan di bulan yang sama: rollback gagal sebelum mengubah apa pun.
    expect(fn () => $migration->down())->toThrow(QueryException::class)
        ->and(Schema::hasColumn('asset_depreciation_runs', 'company_id'))->toBeTrue()
        ->and(Schema::hasIndex('asset_depreciation_runs', 'asset_depr_runs_company_period_unique'))->toBeTrue()
        ->and(AssetDepreciationRun::query()->where('company_id', $companyC->id)->count())->toBe(2);
});

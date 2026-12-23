<?php

use App\Models\Asset;
use App\Models\AssetDepreciationLine;
use App\Models\AssetDepreciationRun;
use App\Models\FiscalYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('assets');

/**
 * Aset seperti yang tersimpan sebelum #1950: nilai buku tidak pernah diisi.
 *
 * @param  array<string, mixed>  $overrides
 */
function abvbAsset(array $overrides = []): Asset
{
    return Asset::factory()->create([
        'status' => 'active',
        'purchase_cost' => 12000000,
        'salvage_value' => 0,
        'useful_life_months' => 48,
        'depreciation_start_date' => '2026-01-01',
        'accumulated_depreciation' => 0,
        'book_value' => 0,
        ...$overrides,
    ]);
}

function abvbBookValue(Asset $asset): ?string
{
    return DB::table('assets')->where('id', $asset->id)->value('book_value');
}

function abvbLine(Asset $asset, string $runStatus): void
{
    AssetDepreciationLine::factory()->create([
        'asset_id' => $asset->id,
        'asset_depreciation_run_id' => AssetDepreciationRun::factory()->create(['status' => $runStatus])->id,
    ]);
}

beforeEach(function () {
    $this->migration = require database_path('migrations/2027_05_18_000200_backfill_book_value_on_undepreciated_assets.php');
});

test('nilai buku aset lama yang belum pernah disusutkan diisi harga perolehannya', function () {
    $zero = abvbAsset();
    $null = abvbAsset(['book_value' => null, 'accumulated_depreciation' => null]);
    $draft = abvbAsset(['status' => 'draft']);
    $trashed = abvbAsset();
    $trashed->delete();
    $onlyVoided = abvbAsset();
    abvbLine($onlyVoided, 'void');

    $this->migration->up();
    $this->migration->up();
    $this->migration->down();

    foreach ([$zero, $null, $draft, $trashed, $onlyVoided] as $asset) {
        expect(abvbBookValue($asset))->toBe('12000000.00');
    }
});

test('aset yang sudah disusutkan, sudah bernilai, atau tanpa harga tidak diubah', function () {
    $fullyDepreciated = abvbAsset(['accumulated_depreciation' => 12000000]);
    $partlyDepreciated = abvbAsset(['accumulated_depreciation' => 2000000]);
    $postedLine = abvbAsset();
    abvbLine($postedLine, 'posted');
    $valued = abvbAsset(['book_value' => 9000000]);
    $free = abvbAsset(['purchase_cost' => 0]);

    $this->migration->up();

    foreach ([[$fullyDepreciated, '0.00'], [$partlyDepreciated, '0.00'], [$postedLine, '0.00'], [$valued, '9000000.00'], [$free, '0.00']] as [$asset, $expected]) {
        expect(abvbBookValue($asset))->toBe($expected);
    }
});

test('aset lama ikut disusutkan setelah migrasi', function () {
    $asset = abvbAsset();
    $period = [
        'fiscal_year_id' => FiscalYear::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31'])->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-01-31',
    ];
    Sanctum::actingAs(createTestUserWithPermissions(['asset_depreciation_run', 'asset_depreciation_run.edit']));

    $empty = postJson('/api/asset-depreciation-runs/calculate', $period)->assertOk()->assertJsonPath('run.lines_count', 0)->json('run');
    postJson("/api/asset-depreciation-runs/{$empty['ulid']}/void")->assertOk();

    $this->migration->up();

    postJson('/api/asset-depreciation-runs/calculate', $period)->assertOk()->assertJsonPath('run.lines_count', 1);
    expect(AssetDepreciationLine::query()->where('asset_id', $asset->id)->value('amount'))->toBe('250000.00');
});

<?php

use App\Exports\AssetStocktakeExport;
use App\Exports\AssetStocktakeVarianceExport;
use App\Models\Asset;
use App\Models\AssetLocation;
use App\Models\AssetStocktake;
use App\Models\AssetStocktakeItem;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('asset-stocktakes');

/**
 * @param  array<int, string>  $extraPermissions
 */
function assetStocktakeScopeUser(Company $company, array $extraPermissions = []): User
{
    return createCompanyUser($company, [
        'asset_stocktake', 'asset_stocktake.create', 'asset_stocktake.edit', 'asset_stocktake.delete', ...$extraPermissions,
    ]);
}

/**
 * @param  array<string, string>  $headers
 */
function assetStocktakeScopeListedIds(string $path, string $query = '', array $headers = []): Collection
{
    return collect(getJson("/api/{$path}?per_page=100{$query}", $headers)->assertOk()->json('data'))->pluck('id');
}

/**
 * Baris hitungan seperti yang dikirim layar stocktake.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function assetStocktakeScopeLine(Asset $asset, array $overrides = []): array
{
    return [
        'asset_id' => $asset->id,
        'expected_branch_id' => $asset->branch_id,
        'expected_location_id' => $asset->asset_location_id,
        'found_branch_id' => null,
        'found_location_id' => null,
        'result' => 'found',
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $this->locationA = AssetLocation::factory()->create(['branch_id' => $this->branchA->id]);
    $this->locationB = AssetLocation::factory()->create(['branch_id' => $this->branchB->id]);
    $this->assetA = Asset::factory()->create([
        'branch_id' => $this->branchA->id, 'asset_location_id' => $this->locationA->id, 'asset_code' => 'FA-2026-0001', 'status' => 'active',
    ]);
    $this->assetB = Asset::factory()->create([
        'branch_id' => $this->branchB->id, 'asset_location_id' => $this->locationB->id, 'asset_code' => 'FA-2026-0002', 'status' => 'active',
    ]);
    $this->stocktakeA = AssetStocktake::factory()->create(['branch_id' => $this->branchA->id, 'reference' => 'ST-2026-0001', 'status' => 'draft']);
    $this->stocktakeB = AssetStocktake::factory()->create(['branch_id' => $this->branchB->id, 'reference' => 'ST-2026-0002', 'status' => 'draft']);
});

test('daftar, pencarian, dan urutan hanya memuat perusahaan aktif', function () {
    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));

    foreach (['', '&search=ST-2026', '&sort_by=branch', '&branch_id=' . $this->branchA->id] as $query) {
        expect(assetStocktakeScopeListedIds('asset-stocktakes', $query)->all())->toBe([$this->stocktakeA->id]);
    }

    foreach (['&search=ST-2026-0002', '&branch_id=' . $this->branchB->id, '&id=' . $this->stocktakeB->id] as $query) {
        expect(assetStocktakeScopeListedIds('asset-stocktakes', $query))->toBeEmpty();
    }
});

test('ekspor hanya memuat perusahaan aktif, juga saat mencari', function () {
    Excel::fake();
    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));

    foreach ([[], ['search' => 'ST-2026']] as $filters) {
        $filename = postJson('/api/asset-stocktakes/export', $filters)->assertOk()->json('filename');
        Excel::assertStored(
            'exports/' . $filename,
            'public',
            fn (AssetStocktakeExport $export): bool => $export->query()->pluck('id')->all() === [$this->stocktakeA->id],
        );
    }
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    $headers = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));
    getJson('/api/asset-stocktakes', $headers)->assertForbidden();

    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA, ['view_all_companies']));
    expect(assetStocktakeScopeListedIds('asset-stocktakes')->all())->toBe([$this->stocktakeA->id])
        ->and(assetStocktakeScopeListedIds('asset-stocktakes', headers: $headers)->all())->toBe([$this->stocktakeB->id]);

    $path = "/api/asset-stocktakes/{$this->stocktakeB->ulid}/items";
    postJson($path, ['items' => [assetStocktakeScopeLine($this->assetB)]])->assertForbidden();
    postJson($path, ['items' => [assetStocktakeScopeLine($this->assetB)]], $headers)->assertOk();
});

test('stocktake perusahaan lain tidak bisa dibaca, diubah, atau dihapus', function () {
    $before = $this->stocktakeB->fresh()->getAttributes();
    $path = "/api/asset-stocktakes/{$this->stocktakeB->ulid}";
    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));

    foreach ([
        getJson($path),
        putJson($path, ['reference' => 'ST-2026-0099']),
        putJson($path, ['status' => 'tidak-dikenal']),
        deleteJson($path),
        getJson("{$path}/items"),
        postJson("{$path}/items", ['items' => [assetStocktakeScopeLine($this->assetB)]]),
        postJson("{$path}/items", ['items' => []]),
    ] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->stocktakeB->fresh()?->getAttributes())->toBe($before)
        ->and(AssetStocktakeItem::query()->count())->toBe(0);
});

test('cabang perusahaan lain ditolak saat menambah atau mengubah stocktake', function () {
    $count = AssetStocktake::query()->count();
    $before = $this->stocktakeA->fresh()->getAttributes();
    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));

    foreach ([
        postJson('/api/asset-stocktakes', [
            'branch_id' => $this->branchB->id, 'reference' => 'ST-2026-0003', 'planned_at' => '2026-02-01', 'status' => 'draft',
        ]),
        postJson('/api/asset-stocktakes', ['branch_id' => $this->branchB->id]),
        putJson("/api/asset-stocktakes/{$this->stocktakeA->ulid}", ['branch_id' => $this->branchB->id]),
    ] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(AssetStocktake::query()->count())->toBe($count)
        ->and($this->stocktakeA->fresh()->getAttributes())->toBe($before);
});

test('satu baris berisi aset, cabang, atau lokasi perusahaan lain menolak seluruh hitungan', function () {
    $before = $this->stocktakeA->fresh()->getAttributes();
    $path = "/api/asset-stocktakes/{$this->stocktakeA->ulid}/items";
    $moved = ['result' => 'moved', 'found_branch_id' => $this->branchA->id, 'found_location_id' => $this->locationA->id];
    $otherAsset = Asset::factory()->create(['branch_id' => $this->branchA->id, 'asset_location_id' => $this->locationA->id]);
    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));

    foreach ([
        assetStocktakeScopeLine($otherAsset, ['asset_id' => $this->assetB->id]),
        assetStocktakeScopeLine($otherAsset, ['expected_branch_id' => $this->branchB->id]),
        assetStocktakeScopeLine($otherAsset, ['expected_location_id' => $this->locationB->id]),
        assetStocktakeScopeLine($otherAsset, [...$moved, 'found_branch_id' => $this->branchB->id]),
        assetStocktakeScopeLine($otherAsset, [...$moved, 'found_location_id' => $this->locationB->id]),
        // Baris tidak lengkap: penolakan perusahaan harus mendahului validasi.
        ['asset_id' => $this->assetB->id],
    ] as $foreignLine) {
        postJson($path, ['items' => [assetStocktakeScopeLine($this->assetA), $foreignLine]])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(AssetStocktakeItem::query()->count())->toBe(0)
        ->and($this->stocktakeA->fresh()->getAttributes())->toBe($before);
});

test('id perusahaan lain yang berbentuk tidak wajar ditolak, id yang tidak ada dijawab validasi', function () {
    $count = AssetStocktake::query()->count();
    $path = "/api/asset-stocktakes/{$this->stocktakeA->ulid}/items";
    $foreign = [
        'asset_id' => $this->assetB->id,
        'expected_branch_id' => $this->branchB->id,
        'expected_location_id' => $this->locationB->id,
        'found_branch_id' => $this->branchB->id,
        'found_location_id' => $this->locationB->id,
    ];
    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));

    foreach ($foreign as $key => $id) {
        // MariaDB membaca "05" dan "5.0" sebagai 5, jadi bentuk ini tidak boleh melewati pemeriksaan perusahaan.
        foreach (["0{$id}", "{$id}.0"] as $value) {
            postJson($path, ['items' => [assetStocktakeScopeLine($this->assetA, [$key => $value])]])->assertForbidden();
        }

        postJson($path, ['items' => [assetStocktakeScopeLine($this->assetA, [$key => 999999])]])
            ->assertUnprocessable()->assertJsonValidationErrors(["items.0.{$key}"]);
    }

    $header = ['reference' => 'ST-2026-0003', 'planned_at' => '2026-02-01', 'status' => 'draft'];
    postJson('/api/asset-stocktakes', [...$header, 'branch_id' => "0{$this->branchB->id}"])->assertForbidden();
    postJson('/api/asset-stocktakes', [...$header, 'branch_id' => 999999])
        ->assertUnprocessable()->assertJsonValidationErrors(['branch_id']);

    expect(AssetStocktakeItem::query()->count())->toBe(0)
        ->and(AssetStocktake::query()->count())->toBe($count);
});

test('rujukan baris diperiksa dengan jumlah query tetap', function () {
    $path = "/api/asset-stocktakes/{$this->stocktakeA->ulid}/items";
    $lines = Asset::factory()->count(12)->create([
        'branch_id' => $this->branchA->id, 'asset_location_id' => $this->locationA->id, 'asset_model_id' => null,
        'department_id' => null, 'employee_id' => null, 'supplier_id' => null,
    ])->map(fn (Asset $asset): array => assetStocktakeScopeLine($asset));
    $refusedQueries = function (int $rows) use ($path, $lines): int {
        // Cabang asing di baris terakhir memastikan aset, lokasi, dan cabang semuanya diperiksa.
        $items = [...$lines->take($rows)->all(), assetStocktakeScopeLine($this->assetA, ['found_branch_id' => $this->branchB->id])];
        DB::flushQueryLog();
        postJson($path, ['items' => $items])->assertForbidden();

        return count(DB::getQueryLog());
    };
    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));
    DB::enableQueryLog();
    $refusedQueries(1);

    expect($refusedQueries(12))->toBe($refusedQueries(2));
});

test('baris otomatis hanya memuat aset dan lokasi perusahaan aktif sehingga bisa langsung disimpan', function () {
    // Data lama: aset perusahaan lain di cabang ini, dan aset sendiri yang tercatat di lokasi perusahaan lain.
    Asset::factory()->create(['branch_id' => $this->branchA->id, 'company_id' => $this->companyB->id, 'status' => 'active']);
    $misplaced = Asset::factory()->create([
        'branch_id' => $this->branchA->id, 'asset_location_id' => $this->locationB->id, 'status' => 'active',
    ]);
    $path = "/api/asset-stocktakes/{$this->stocktakeA->ulid}/items";
    Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));

    $lines = collect(getJson($path)->assertOk()->json('data'));
    expect($lines->pluck('expected_location_id', 'asset_id')->all())
        ->toBe([$this->assetA->id => $this->locationA->id, $misplaced->id => null]);

    postJson($path, ['items' => $lines->map(fn (array $line): array => [...$line, 'result' => 'found'])->all()])->assertOk();
    expect(AssetStocktakeItem::query()->orderBy('asset_id')->pluck('asset_id')->all())->toBe([$this->assetA->id, $misplaced->id]);
});

test('perusahaan kedua tetap bisa menjalankan stocktake cabangnya sendiri', function () {
    Sanctum::actingAs(assetStocktakeScopeUser($this->companyB));

    postJson('/api/asset-stocktakes', [
        'branch_id' => $this->branchB->id, 'reference' => 'ST-2026-0003', 'planned_at' => '2026-02-01', 'status' => 'draft',
    ])->assertCreated();
    postJson("/api/asset-stocktakes/{$this->stocktakeB->ulid}/items", ['items' => [assetStocktakeScopeLine($this->assetB, [
        'result' => 'moved', 'found_branch_id' => $this->branchB->id, 'found_location_id' => $this->locationB->id,
    ])]])->assertOk();

    expect($this->stocktakeB->fresh()->status)->toBe('in_progress')
        ->and($this->stocktakeB->items()->pluck('found_location_id')->all())->toBe([$this->locationB->id]);
});

describe('laporan selisih', function () {
    beforeEach(function () {
        $this->varianceA = AssetStocktakeItem::factory()->create([
            'asset_stocktake_id' => $this->stocktakeA->id, 'asset_id' => $this->assetA->id, 'result' => 'missing',
        ]);
        $this->varianceB = AssetStocktakeItem::factory()->create([
            'asset_stocktake_id' => $this->stocktakeB->id, 'asset_id' => $this->assetB->id, 'result' => 'missing',
        ]);
    });

    test('daftar, pencarian, dan urutan hanya memuat perusahaan aktif', function () {
        Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));

        foreach (['', '&search=FA-2026', '&result=missing', '&sort_by=stocktake_reference', '&sort_by=expected_branch'] as $query) {
            expect(assetStocktakeScopeListedIds('asset-stocktake-variances', $query)->all())->toBe([$this->varianceA->id]);
        }

        foreach ([
            '&search=FA-2026-0002', '&branch_id=' . $this->branchB->id, '&asset_stocktake_id=' . $this->stocktakeB->id,
        ] as $query) {
            expect(assetStocktakeScopeListedIds('asset-stocktake-variances', $query))->toBeEmpty();
        }
    });

    test('ekspor hanya memuat perusahaan aktif, juga saat mencari', function () {
        Excel::fake();
        Sanctum::actingAs(assetStocktakeScopeUser($this->companyA));

        foreach ([
            [[], [$this->varianceA->id]],
            [['search' => 'FA-2026'], [$this->varianceA->id]],
            [['asset_stocktake_id' => $this->stocktakeB->id], []],
        ] as [$filters, $expected]) {
            $filename = postJson('/api/asset-stocktake-variances/export', $filters)->assertOk()->json('filename');
            Excel::assertStored(
                'exports/' . $filename,
                'public',
                fn (AssetStocktakeVarianceExport $export): bool => $export->collection()->pluck('id')->all() === $expected,
            );
        }
    });

    test('pemegang view_all_companies melihat dan mengekspor perusahaan yang dipilih saja', function () {
        Excel::fake();
        $headers = ['X-Company-Id' => (string) $this->companyB->id];
        Sanctum::actingAs(assetStocktakeScopeUser($this->companyA, ['view_all_companies']));

        expect(assetStocktakeScopeListedIds('asset-stocktake-variances')->all())->toBe([$this->varianceA->id])
            ->and(assetStocktakeScopeListedIds('asset-stocktake-variances', headers: $headers)->all())->toBe([$this->varianceB->id]);

        $filename = postJson('/api/asset-stocktake-variances/export', [], $headers)->assertOk()->json('filename');
        Excel::assertStored(
            'exports/' . $filename,
            'public',
            fn (AssetStocktakeVarianceExport $export): bool => $export->collection()->pluck('id')->all() === [$this->varianceB->id],
        );
    });
});

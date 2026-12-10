<?php

use App\Models\AssetCategory;
use App\Models\AssetDepreciationRun;
use App\Models\AssetLocation;
use App\Models\AssetMaintenance;
use App\Models\AssetModel;
use App\Models\AssetMovement;
use App\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ulid');

/**
 * Sub-domain Aset Tetap Gelombang 4 (#1276, Refs #817).
 *
 * Catatan isolasi: keenam tabel legacy ini tidak memiliki `company_id` (data master
 * bersama; hanya `assets` yang ber-`company_id`), sehingga controller memang tidak
 * menerapkan batas perusahaan. Selaras keputusan #817 bahwa ULID bukan kontrol akses,
 * isolasi yang diuji di sini adalah izin (403) dan filter cabang `asset_locations`.
 *
 * @return array<string, array{0: class-string, 1: string, 2: string, 3: string, 4: callable, 5: string, 6: bool}>
 */
function fixedAssetUlidCases(): array
{
    return [
        'asset-categories' => [AssetCategory::class, 'asset_categories', 'asset-categories', 'asset_category', fn (AssetCategory $record): array => ['code' => $record->code, 'name' => 'Kategori Aset Diperbarui'], 'name', true],
        'asset-locations' => [AssetLocation::class, 'asset_locations', 'asset-locations', 'asset_location', fn (): array => ['name' => 'Lokasi Aset Diperbarui'], 'name', true],
        'asset-models' => [AssetModel::class, 'asset_models', 'asset-models', 'asset_model', fn (): array => ['model_name' => 'Model Aset Diperbarui'], 'model_name', true],
        'asset-movements' => [AssetMovement::class, 'asset_movements', 'asset-movements', 'asset_movement', fn (AssetMovement $record): array => ['notes' => 'Mutasi aset diperbarui', 'moved_at' => $record->moved_at->toIso8601String()], 'notes', false],
        'asset-maintenances' => [AssetMaintenance::class, 'asset_maintenances', 'asset-maintenances', 'asset_maintenance', fn (): array => ['notes' => 'Perawatan aset diperbarui'], 'notes', true],
    ];
}

function fixedAssetUlidActor(string $permission): void
{
    Sanctum::actingAs(createTestUserWithPermissions([$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete"]), ['*']);
}

foreach (fixedAssetUlidCases() as $label => [$model, $table, $path, $permission, $updatePayload, $updateKey, $supportsIdLookup]) {
    describe("ULID publik {$label}", function () use ($model, $table, $path, $permission, $updatePayload, $updateKey, $supportsIdLookup) {
        test('kolom ulid NOT NULL + UNIQUE dan terisi 26 karakter lowercase saat dibuat', function () use ($model, $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

            expect($column)->not->toBeNull()
                ->and($column['nullable'])->toBeFalse()
                ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

            $record = $model::factory()->create();

            expect($record->ulid)->toBeString()->toHaveLength(26)
                ->and($record->ulid)->toBe(strtolower($record->ulid))
                ->and((new $model)->getRouteKeyName())->toBe('ulid');
        });

        test('show update destroy menerima ulid dan JSON memuat id + ulid', function () use ($model, $path, $permission, $updatePayload, $updateKey) {
            fixedAssetUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->ulid}")
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid);

            $payload = $updatePayload($record);

            putJson("/api/{$path}/{$record->ulid}", $payload)
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid)
                ->assertJsonPath("data.{$updateKey}", $payload[$updateKey]);

            deleteJson("/api/{$path}/{$record->ulid}")->assertSuccessful();
        });

        test('fallback numerik nonaktif menolak id numerik dan ulid acak 404 sedangkan ulid 200', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            fixedAssetUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")->assertNotFound();
            putJson("/api/{$path}/{$record->id}", ['notes' => 'X'])->assertNotFound();
            deleteJson("/api/{$path}/{$record->id}")->assertNotFound();
            getJson('/api/' . $path . '/' . strtolower((string) Str::ulid()))->assertNotFound();
            getJson("/api/{$path}/{$record->ulid}")->assertOk();
        });

        test('fallback numerik aktif tetap melayani id numerik selama transisi', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => true]);
            fixedAssetUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('index memuat ulid pada setiap baris dan lookup id eksak tidak membocorkan baris lain', function () use ($model, $path, $permission, $supportsIdLookup) {
            fixedAssetUlidActor($permission);
            $record = $model::factory()->create();
            $other = $model::factory()->create();

            getJson("/api/{$path}?per_page=100")
                ->assertOk()
                ->assertJsonFragment(['id' => $record->id, 'ulid' => $record->ulid]);

            if (! $supportsIdLookup) {
                return;
            }

            $ids = collect(getJson("/api/{$path}?id={$record->id}&per_page=50")->assertOk()->json('data'))->pluck('id')->all();

            expect($ids)->toBe([$record->id])
                ->and(in_array($other->id, $ids, true))->toBeFalse();
        });

        test('user tanpa permission ditolak 403 pada index dan aksi ber-ulid', function () use ($model, $path) {
            Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
            $record = $model::factory()->create();

            getJson("/api/{$path}")->assertForbidden();
            getJson("/api/{$path}/{$record->ulid}")->assertForbidden();
            putJson("/api/{$path}/{$record->ulid}", ['notes' => 'X'])->assertForbidden();
        });
    });
}

describe('ULID publik asset-depreciation-runs', function () {
    test('kolom ulid NOT NULL + UNIQUE dan terisi 26 karakter lowercase saat dibuat', function () {
        $column = collect(Schema::getColumns('asset_depreciation_runs'))->firstWhere('name', 'ulid');

        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeFalse()
            ->and(Schema::hasIndex('asset_depreciation_runs', ['ulid'], 'unique'))->toBeTrue();

        $run = AssetDepreciationRun::factory()->create();

        expect($run->ulid)->toBeString()->toHaveLength(26)
            ->and($run->ulid)->toBe(strtolower($run->ulid))
            ->and((new AssetDepreciationRun)->getRouteKeyName())->toBe('ulid');
    });

    test('index dan lines menerima ulid serta JSON memuat id + ulid', function () {
        fixedAssetUlidActor('asset_depreciation_run');
        $run = AssetDepreciationRun::factory()->create();

        getJson('/api/asset-depreciation-runs?per_page=100')
            ->assertOk()
            ->assertJsonFragment(['id' => $run->id, 'ulid' => $run->ulid]);

        getJson("/api/asset-depreciation-runs/{$run->ulid}/lines")->assertOk();
    });

    test('fallback numerik nonaktif menolak id numerik dan ulid acak 404 sedangkan ulid 200', function () {
        config(['ulid.numeric_route_fallback' => false]);
        fixedAssetUlidActor('asset_depreciation_run');
        $run = AssetDepreciationRun::factory()->create();

        getJson("/api/asset-depreciation-runs/{$run->id}/lines")->assertNotFound();
        getJson('/api/asset-depreciation-runs/' . strtolower((string) Str::ulid()) . '/lines')->assertNotFound();
        getJson("/api/asset-depreciation-runs/{$run->ulid}/lines")->assertOk();
    });

    test('fallback numerik aktif tetap melayani id numerik selama transisi', function () {
        config(['ulid.numeric_route_fallback' => true]);
        fixedAssetUlidActor('asset_depreciation_run');
        $run = AssetDepreciationRun::factory()->create();

        getJson("/api/asset-depreciation-runs/{$run->id}/lines")->assertOk();
    });

    test('user tanpa permission ditolak 403 pada index dan lines ber-ulid', function () {
        Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
        $run = AssetDepreciationRun::factory()->create();

        getJson('/api/asset-depreciation-runs')->assertForbidden();
        getJson("/api/asset-depreciation-runs/{$run->ulid}/lines")->assertForbidden();
    });
});

test('update asset category lewat ulid mengabaikan PK sendiri pada aturan unique kode', function () {
    fixedAssetUlidActor('asset_category');
    $category = AssetCategory::factory()->create(['code' => 'AC-UNIQUE-1276']);
    AssetCategory::factory()->create(['code' => 'AC-LAIN-1276']);

    putJson("/api/asset-categories/{$category->ulid}", [
        'code' => 'AC-UNIQUE-1276',
        'name' => 'Kategori Tetap',
    ])->assertOk()->assertJsonPath('data.code', 'AC-UNIQUE-1276');

    putJson("/api/asset-categories/{$category->ulid}", [
        'code' => 'AC-LAIN-1276',
        'name' => 'Kategori Duplikat',
    ])->assertUnprocessable()->assertJsonValidationErrors(['code']);
});

test('index asset-locations memfilter cabang sehingga lokasi cabang lain tidak bocor di daftar', function () {
    fixedAssetUlidActor('asset_location');
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $locationA = AssetLocation::factory()->create(['branch_id' => $branchA->id]);
    $locationB = AssetLocation::factory()->create(['branch_id' => $branchB->id]);

    $ids = collect(getJson("/api/asset-locations?branch_id={$branchA->id}&per_page=100")->assertOk()->json('data'))
        ->pluck('id')
        ->all();

    expect($ids)->toContain($locationA->id)
        ->and($ids)->not->toContain($locationB->id);
});

test('down lalu up migrasi fixed asset menghapus dan mengisi ulang kolom ulid secara idempoten', function () {
    $tables = [
        'asset_categories' => AssetCategory::factory()->create(),
        'asset_locations' => AssetLocation::factory()->create(),
        'asset_models' => AssetModel::factory()->create(),
        'asset_movements' => AssetMovement::factory()->create(),
        'asset_maintenances' => AssetMaintenance::factory()->create(),
        'asset_depreciation_runs' => AssetDepreciationRun::factory()->create(),
    ];

    $migration = require base_path('database/migrations/2027_01_02_000010_add_ulid_to_fixed_asset_tables.php');

    $migration->down();

    foreach (array_keys($tables) as $table) {
        expect(Schema::hasColumn($table, 'ulid'))->toBeFalse();
    }

    $migration->up();

    foreach ($tables as $table => $record) {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');
        $ulid = DB::table($table)->where('id', $record->id)->value('ulid');

        expect($column['nullable'])->toBeFalse()
            ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue()
            ->and($ulid)->toBeString()->toHaveLength(26)
            ->and($ulid)->toBe(strtolower($ulid));
    }

    $migration->up();

    foreach ($tables as $table => $record) {
        expect(DB::table($table)->where('id', $record->id)->value('ulid'))->toBeString();
    }
});

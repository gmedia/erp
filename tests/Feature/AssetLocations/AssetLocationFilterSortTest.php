<?php

use App\Models\AssetLocation;
use App\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('asset-locations');

/**
 * ID baris sesuai urutan di JSON daftar atau di berkas xlsx hasil ekspor.
 *
 * @param  array<string, int|string>  $params
 * @return array<int, int>
 */
function assetLocationFilterSortIds(string $surface, array $params): array
{
    if ($surface === 'list') {
        return getJson('/api/asset-locations?' . http_build_query([...$params, 'per_page' => 100]))
            ->assertOk()
            ->json('data.*.id');
    }

    $filename = postJson('/api/asset-locations/export', $params)->assertOk()->json('filename');
    $rows = Excel::toArray(null, 'exports/' . $filename, 'public')[0];
    $column = array_search('ID', array_shift($rows), true);

    return collect($rows)->pluck($column)->map(fn (mixed $id): int => (int) $id)->all();
}

beforeEach(function () {
    Storage::fake('public');
    Sanctum::actingAs(createTestUserWithPermissions(['asset_location']), ['*']);

    // Urutan pembuatan sengaja berbeda dari urutan nama, supaya urutan id tidak lolos sebagai urutan nama.
    $this->surabaya = Branch::factory()->create(['name' => 'Cabang Surabaya']);
    $this->bandung = Branch::factory()->create(['name' => 'Cabang Bandung']);
    $this->malang = Branch::factory()->create(['name' => 'Cabang Malang']);
});

test('search works together with sorting by branch', function (string $surface) {
    $jakartaBarat = Branch::factory()->create(['name' => 'Cabang Jakarta Barat']);
    $inSurabaya = AssetLocation::factory()->create(['branch_id' => $this->surabaya->id, 'code' => 'RK-01', 'name' => 'Rak Barat']);
    $inBandung = AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'code' => 'LM-01', 'name' => 'Lemari Barat']);
    $inMalang = AssetLocation::factory()->create(['branch_id' => $this->malang->id, 'code' => 'BARAT-01', 'name' => 'Ruang Arsip']);
    // Hanya nama cabangnya yang cocok, jadi tidak boleh ikut.
    AssetLocation::factory()->create(['branch_id' => $jakartaBarat->id, 'code' => 'GD-01', 'name' => 'Gudang Utama']);

    $params = ['search' => 'Barat', 'sort_by' => 'branch'];

    expect(assetLocationFilterSortIds($surface, [...$params, 'sort_direction' => 'asc']))
        ->toBe([$inBandung->id, $inMalang->id, $inSurabaya->id])
        ->and(assetLocationFilterSortIds($surface, [...$params, 'sort_direction' => 'desc']))
        ->toBe([$inSurabaya->id, $inMalang->id, $inBandung->id]);
})->with(['list', 'export']);

test('branch filter works together with sorting by parent', function (string $surface) {
    $parentC = AssetLocation::factory()->create(['branch_id' => $this->malang->id, 'name' => 'Gudang Cempaka']);
    $parentA = AssetLocation::factory()->create(['branch_id' => $this->malang->id, 'name' => 'Gudang Anggrek']);
    $root = AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'name' => 'Gudang Bougenville']);

    $underC = AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'parent_id' => $parentC->id]);
    $underA = AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'parent_id' => $parentA->id]);
    $underRoot = AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'parent_id' => $root->id]);
    // Hanya cabang induknya yang cocok, jadi tidak boleh ikut.
    AssetLocation::factory()->create(['branch_id' => $this->surabaya->id, 'parent_id' => $root->id]);

    $params = ['branch_id' => $this->bandung->id, 'sort_by' => 'parent'];

    // Lokasi tanpa induk tetap ikut: NULL di awal saat asc, di akhir saat desc.
    expect(assetLocationFilterSortIds($surface, [...$params, 'sort_direction' => 'asc']))
        ->toBe([$root->id, $underA->id, $underRoot->id, $underC->id])
        ->and(assetLocationFilterSortIds($surface, [...$params, 'sort_direction' => 'desc']))
        ->toBe([$underC->id, $underRoot->id, $underA->id, $root->id]);
})->with(['list', 'export']);

test('parent filter works together with sorting by parent', function (string $surface) {
    $root = AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'name' => 'Gudang Utama']);
    $otherRoot = AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'name' => 'Gudang Cadangan']);
    $first = AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'parent_id' => $root->id]);
    $second = AssetLocation::factory()->create(['branch_id' => $this->surabaya->id, 'parent_id' => $root->id]);
    AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'parent_id' => $otherRoot->id]);
    // Hanya induk dari induknya yang cocok, jadi tidak boleh ikut.
    AssetLocation::factory()->create(['branch_id' => $this->bandung->id, 'parent_id' => $first->id]);

    $params = ['parent_id' => $root->id, 'sort_by' => 'parent'];

    // Semua baris berinduk sama, jadi nama induk tidak menentukan urutan di antara mereka.
    foreach (['asc', 'desc'] as $direction) {
        expect(assetLocationFilterSortIds($surface, [...$params, 'sort_direction' => $direction]))
            ->toEqualCanonicalizing([$first->id, $second->id]);
    }
})->with(['list', 'export']);

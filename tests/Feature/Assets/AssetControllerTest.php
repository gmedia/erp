<?php

namespace Tests\Feature\Assets;

use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetMovement;
use App\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertSoftDeleted;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('assets');

beforeEach(function () {
    $user = createTestUserWithPermissions(['asset', 'asset.create', 'asset.edit', 'asset.delete']);
    Sanctum::actingAs($user, ['*']);
});

test('it returns asset index', function () {
    Asset::factory()->count(3)->create();

    $response = getJson('/api/assets');

    $response->assertStatus(200)
        ->assertJsonStructure(['data', 'meta', 'links']);
});

test('it stores new asset', function () {
    $category = AssetCategory::factory()->create();
    $branch = Branch::factory()->create();

    $data = [
        'asset_code' => 'AST-001',
        'name' => 'Test Asset',
        'asset_category_id' => $category->id,
        'branch_id' => $branch->id,
        'purchase_date' => '2023-01-01',
        'purchase_cost' => 1000000,
        'currency' => 'IDR',
        'status' => 'active',
        'depreciation_method' => 'straight_line',
    ];

    $response = postJson('/api/assets', $data);

    $response->assertStatus(201);
    assertDatabaseHas('assets', ['asset_code' => 'AST-001']);
});

test('it shows asset', function () {
    $asset = Asset::factory()->create();

    $response = getJson("/api/assets/{$asset->ulid}");

    $response->assertStatus(200)
        ->assertJsonPath('data.id', $asset->id);
});

test('it updates existing asset', function () {
    $asset = Asset::factory()->create();

    $response = putJson("/api/assets/{$asset->ulid}", [
        'name' => 'Updated Name',
    ]);

    $response->assertStatus(200);
    assertDatabaseHas('assets', [
        'id' => $asset->id,
        'name' => 'Updated Name',
    ]);
});

test('it soft deletes asset', function () {
    $asset = Asset::factory()->create();

    $response = deleteJson("/api/assets/{$asset->ulid}");

    $response->assertStatus(200);
    assertSoftDeleted('assets', ['id' => $asset->id]);
});

test('it syncs initial movement during asset creation', function () {
    $category = AssetCategory::factory()->create();
    $branch = Branch::factory()->create();

    $data = [
        'asset_code' => 'AST-002',
        'name' => 'Asset with Movement',
        'asset_category_id' => $category->id,
        'branch_id' => $branch->id,
        'purchase_date' => '2023-05-01',
        'purchase_cost' => 5000000,
        'currency' => 'IDR',
        'status' => 'active',
        'depreciation_method' => 'straight_line',
    ];

    postJson('/api/assets', $data);

    $asset = Asset::where('asset_code', 'AST-002')->first();

    assertDatabaseHas('asset_movements', [
        'asset_id' => $asset->id,
        'movement_type' => 'acquired',
        'moved_at' => '2023-05-01 00:00:00',
        'to_branch_id' => $branch->id,
    ]);
});

test('it syncs initial movement when purchase_cost or purchase_date changes during update', function () {
    $asset = Asset::factory()->create([
        'purchase_date' => '2023-01-01',
        'purchase_cost' => 1000000,
    ]);

    // Update case in AssetController uses updateOrCreate with acquired type
    putJson("/api/assets/{$asset->ulid}", [
        'purchase_date' => '2023-02-01',
        'purchase_cost' => 2000000,
    ]);

    assertDatabaseHas('asset_movements', [
        'asset_id' => $asset->id,
        'movement_type' => 'acquired',
        'moved_at' => '2023-02-01 00:00:00',
    ]);
});

test('it does not change movement when only name changes during update', function () {
    $asset = Asset::factory()->create([
        'purchase_date' => '2023-01-01',
        'purchase_cost' => 1000000,
    ]);

    // Ensure movement exists via controller or direct
    AssetMovement::create([
        'asset_id' => $asset->id,
        'movement_type' => 'acquired',
        'moved_at' => '2023-01-01 00:00:00',
        'to_branch_id' => $asset->branch_id,
    ]);

    putJson("/api/assets/{$asset->ulid}", [
        'name' => 'Just a name change',
    ]);

    assertDatabaseHas('asset_movements', [
        'asset_id' => $asset->id,
        'movement_type' => 'acquired',
        'moved_at' => '2023-01-01 00:00:00',
    ]);
});

test('it excludes disposed assets from the picker but keeps lost assets', function () {
    $active = Asset::factory()->create(['status' => 'active']);
    $lost = Asset::factory()->create(['status' => 'lost']);
    $disposed = Asset::factory()->create(['status' => 'disposed']);

    $response = getJson('/api/assets?exclude_status=disposed&per_page=100');

    $response->assertStatus(200);
    $ids = collect($response->json('data'))->pluck('id')->all();

    expect($ids)->toContain($active->id, $lost->id)
        ->and($ids)->not->toContain($disposed->id);
});

test('it exports assets', function () {
    Asset::factory()->count(5)->create();

    $response = postJson('/api/assets/export');

    $response->assertStatus(200)
        ->assertJsonStructure(['url', 'filename']);
});

test('it exports assets with filters', function () {
    $branch = Branch::factory()->create();
    $category = AssetCategory::factory()->create();
    Asset::factory()->create(['branch_id' => $branch->id]);
    Asset::factory()->create(['asset_category_id' => $category->id]);

    // Filter by branch
    $response = postJson('/api/assets/export', ['branch_id' => $branch->id]);
    $response->assertStatus(200);

    // Filter by category
    $response = postJson('/api/assets/export', ['asset_category_id' => $category->id]);
    $response->assertStatus(200);

    // Filter by status
    $response = postJson('/api/assets/export', ['status' => 'active']);
    $response->assertStatus(200);
});

test('index default order is newest first with id tie-break', function () {
    $sameTime = '2026-02-01 08:00:00';
    $older = Asset::factory()->create(['created_at' => $sameTime, 'updated_at' => $sameTime]);
    $newer = Asset::factory()->create(['created_at' => $sameTime, 'updated_at' => $sameTime]);

    $ids = collect(getJson('/api/assets?per_page=100')->json('data'))->pluck('id')->all();

    expect(array_search($newer->id, $ids, true))->toBeLessThan(array_search($older->id, $ids, true));
});

test('it clears depreciation settings sent as null and keeps the ones left out', function () {
    $asset = Asset::factory()->create([
        'depreciation_method' => 'declining_balance',
        'depreciation_start_date' => '2026-01-01',
        'useful_life_months' => 48,
        'salvage_value' => 500000,
        'depreciation_expense_account_id' => Account::factory(),
        'accumulated_depr_account_id' => Account::factory(),
    ]);

    putJson("/api/assets/{$asset->ulid}", ['name' => 'Mesin Fotokopi Lantai 2'])->assertOk();
    expect($asset->refresh())
        ->useful_life_months->toBe(48)
        ->salvage_value->toBe('500000.00')
        ->depreciation_expense_account_id->not->toBeNull();

    // Form ubah mengirim string kosong untuk kolom yang dikosongkan pengguna.
    putJson("/api/assets/{$asset->ulid}", [
        'depreciation_start_date' => null,
        'useful_life_months' => '',
        'salvage_value' => '',
        'depreciation_expense_account_id' => '',
        'accumulated_depr_account_id' => '',
    ])->assertOk();
    expect($asset->refresh())
        ->depreciation_method->toBe('declining_balance')
        ->depreciation_start_date->toBeNull()
        ->useful_life_months->toBeNull()
        ->salvage_value->toBeNull()
        ->depreciation_expense_account_id->toBeNull()
        ->accumulated_depr_account_id->toBeNull();
});

test('it returns the depreciation accounts the edit form shows', function () {
    $expense = Account::factory()->create(['code' => '53000', 'name' => 'Beban Penyusutan']);
    $asset = Asset::factory()->create(['depreciation_expense_account_id' => $expense->id]);
    $account = ['id' => $expense->id, 'code' => '53000', 'name' => 'Beban Penyusutan'];

    getJson('/api/assets')->assertOk()
        ->assertJsonPath('data.0.depreciation_expense_account', $account)
        ->assertJsonPath('data.0.accumulated_depr_account', null);
    getJson("/api/assets/{$asset->ulid}")->assertOk()
        ->assertJsonPath('data.depreciation_expense_account', $account);
});

test('it fills the useful life of a new asset from its category unless one is sent', function (?int $categoryDefault, array $fields, ?int $expected) {
    $response = postJson('/api/assets', [
        'asset_code' => 'FA-2026-0042',
        'name' => 'Mesin Fotokopi Kantor',
        'asset_category_id' => AssetCategory::factory()->create(['useful_life_months_default' => $categoryDefault])->id,
        'branch_id' => Branch::factory()->create()->id,
        'purchase_date' => '2026-01-15',
        'purchase_cost' => 12000000,
        'currency' => 'IDR',
        'status' => 'active',
        'depreciation_method' => 'declining_balance',
        ...$fields,
    ])->assertCreated()->assertJsonPath('data.useful_life_months', $expected);

    expect(Asset::query()->findOrFail($response->json('data.id')))
        ->useful_life_months->toBe($expected)
        ->depreciation_method->toBe('declining_balance');
})->with([
    'left out' => [36, [], 36],
    'null' => [36, ['useful_life_months' => null], 36],
    // Form tambah mengirim string kosong untuk kolom yang tidak diisi.
    'blank' => [36, ['useful_life_months' => ''], 36],
    'sent' => [36, ['useful_life_months' => 60], 60],
    'zero means not depreciated' => [36, ['useful_life_months' => 0], 0],
    'category without a default' => [null, [], null],
]);

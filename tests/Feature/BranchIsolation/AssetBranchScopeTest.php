<?php

use App\Exports\AssetExport;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('branch-isolation', 'assets');

/**
 * Pengguna ber-cabang (tanpa view_all_branches) bila $branch diberikan; null = tanpa cabang.
 */
function assetScopeUser(?Branch $branch, bool $viewAll = false): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $names = ['asset', 'asset.create', 'asset.edit', 'asset.delete'];
    if ($viewAll) {
        $names[] = 'view_all_branches';
    }

    $ids = [];
    foreach ($names as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

function assetPayload(int $branchId, int $categoryId, string $code): array
{
    return [
        'asset_code' => $code,
        'name' => 'Laptop Kantor',
        'asset_category_id' => $categoryId,
        'branch_id' => $branchId,
        'purchase_date' => '2026-01-10',
        'purchase_cost' => 15000000,
        'currency' => 'IDR',
        'status' => 'active',
        'depreciation_method' => 'straight_line',
    ];
}

describe('Aset: pengguna cabang tanpa view_all_branches', function () {
    test('index hanya memuat aset cabang sendiri meskipun branch_id cabang lain dikirim', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownAsset = Asset::factory()->create(['branch_id' => $branchA->id, 'name' => 'Aset Cabang A']);
        $otherAsset = Asset::factory()->create(['branch_id' => $branchB->id, 'name' => 'Aset Cabang B']);

        Sanctum::actingAs(assetScopeUser($branchA), ['*']);

        $response = getJson("/api/assets?branch_id={$branchB->id}");

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        expect($ids)->toContain($ownAsset->id)
            ->and($ids)->not->toContain($otherAsset->id);
    });

    test('index dengan search tetap dibatasi ke cabang sendiri', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownAsset = Asset::factory()->create(['branch_id' => $branchA->id, 'name' => 'Proyektor Rapat']);
        $otherAsset = Asset::factory()->create(['branch_id' => $branchB->id, 'name' => 'Proyektor Rapat']);

        Sanctum::actingAs(assetScopeUser($branchA), ['*']);

        $response = getJson("/api/assets?search=Proyektor&branch_id={$branchB->id}");

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        expect($ids)->toContain($ownAsset->id)
            ->and($ids)->not->toContain($otherAsset->id);
    });

    test('show aset cabang lain ditolak dengan 404', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherAsset = Asset::factory()->create(['branch_id' => $branchB->id]);

        Sanctum::actingAs(assetScopeUser($branchA), ['*']);

        getJson("/api/assets/{$otherAsset->ulid}")->assertNotFound();
    });

    test('show aset cabang sendiri berhasil', function () {
        $branchA = Branch::factory()->create();
        $ownAsset = Asset::factory()->create(['branch_id' => $branchA->id]);

        Sanctum::actingAs(assetScopeUser($branchA), ['*']);

        getJson("/api/assets/{$ownAsset->ulid}")->assertOk();
    });

    test('update aset cabang lain ditolak dengan 404 dan data tidak berubah', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherAsset = Asset::factory()->create(['branch_id' => $branchB->id, 'name' => 'Asal']);

        Sanctum::actingAs(assetScopeUser($branchA), ['*']);

        putJson("/api/assets/{$otherAsset->ulid}", ['name' => 'Diubah'])->assertNotFound();

        expect($otherAsset->fresh()->name)->toBe('Asal');
    });

    test('destroy aset cabang lain ditolak dengan 404 dan tidak terhapus', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherAsset = Asset::factory()->create(['branch_id' => $branchB->id]);

        Sanctum::actingAs(assetScopeUser($branchA), ['*']);

        deleteJson("/api/assets/{$otherAsset->ulid}")->assertNotFound();

        expect(Asset::query()->whereKey($otherAsset->id)->exists())->toBeTrue();
    });

    test('store dengan branch_id cabang lain ditolak', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $category = AssetCategory::factory()->create();

        Sanctum::actingAs(assetScopeUser($branchA), ['*']);

        postJson('/api/assets', assetPayload($branchB->id, $category->id, 'AST-CROSS-1'))
            ->assertForbidden();

        expect(Asset::query()->where('asset_code', 'AST-CROSS-1')->exists())->toBeFalse();
    });

    test('update yang memindahkan aset ke cabang lain ditolak', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownAsset = Asset::factory()->create(['branch_id' => $branchA->id]);

        Sanctum::actingAs(assetScopeUser($branchA), ['*']);

        putJson("/api/assets/{$ownAsset->ulid}", ['branch_id' => $branchB->id])->assertForbidden();

        expect($ownAsset->fresh()->branch_id)->toBe($branchA->id);
    });

    test('export hanya memuat aset cabang sendiri meskipun branch_id cabang lain dikirim', function () {
        Excel::fake();
        Storage::fake('public');
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        Asset::factory()->create(['branch_id' => $branchA->id]);
        Asset::factory()->create(['branch_id' => $branchB->id]);

        Sanctum::actingAs(assetScopeUser($branchA), ['*']);

        $response = postJson('/api/assets/export', ['branch_id' => $branchB->id]);

        $response->assertOk()->assertJsonStructure(['url', 'filename']);

        // Verifikasi isi export: query yang dibangun harus hanya menyentuh cabang A.
        Excel::assertStored(
            'exports/' . $response->json('filename'),
            'public',
            function (AssetExport $export) use ($branchA): bool {
                $branchIds = $export->query()->pluck('branch_id')->unique()->values()->all();

                // Harus berisi cabang A (tidak kosong) dan tidak ada cabang lain.
                return $branchIds === [$branchA->id];
            },
        );
    });
});

describe('Aset: pengguna dengan view_all_branches', function () {
    test('melihat aset lintas cabang dan dapat memfilter branch_id', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $assetA = Asset::factory()->create(['branch_id' => $branchA->id]);
        $assetB = Asset::factory()->create(['branch_id' => $branchB->id]);

        Sanctum::actingAs(assetScopeUser(null, viewAll: true), ['*']);

        $all = collect(getJson('/api/assets')->json('data'))->pluck('id')->all();
        expect($all)->toContain($assetA->id, $assetB->id);

        $filtered = collect(getJson("/api/assets?branch_id={$branchB->id}")->json('data'))->pluck('id')->all();
        expect($filtered)->toContain($assetB->id)
            ->and($filtered)->not->toContain($assetA->id);
    });

    test('dapat show dan update aset cabang lain', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherAsset = Asset::factory()->create(['branch_id' => $branchB->id, 'name' => 'Asal']);

        Sanctum::actingAs(assetScopeUser($branchA, viewAll: true), ['*']);

        getJson("/api/assets/{$otherAsset->ulid}")->assertOk();
        putJson("/api/assets/{$otherAsset->ulid}", ['name' => 'Diubah'])->assertOk();

        expect($otherAsset->fresh()->name)->toBe('Diubah');
    });
});

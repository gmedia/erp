<?php

use App\Exports\AssetMaintenanceExport;
use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('asset-maintenances');

/**
 * @param  array<int, string>  $extraPermissions
 */
function maintenanceScopeUser(Company $company, array $extraPermissions = []): User
{
    return createCompanyUser($company, [
        'asset_maintenance', 'asset_maintenance.create', 'asset_maintenance.edit', 'asset_maintenance.delete', ...$extraPermissions,
    ]);
}

/**
 * @param  array<string, string>  $headers
 */
function maintenanceScopeListedIds(string $query = '', array $headers = []): Collection
{
    return collect(getJson('/api/asset-maintenances?per_page=100' . $query, $headers)->assertOk()->json('data'))->pluck('id');
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $this->assetA = Asset::factory()->create(['branch_id' => $this->branchA->id, 'asset_code' => 'FA-2026-0001']);
    $this->assetB = Asset::factory()->create(['branch_id' => $this->branchB->id, 'asset_code' => 'FA-2026-0002']);
    $this->supplierA = Supplier::factory()->create(['branch_id' => $this->branchA->id]);
    $this->supplierB = Supplier::factory()->create(['branch_id' => $this->branchB->id]);
    $this->maintenanceA = AssetMaintenance::factory()->create([
        'asset_id' => $this->assetA->id, 'supplier_id' => $this->supplierA->id, 'notes' => 'Servis pendingin ruang server',
    ]);
    $this->maintenanceB = AssetMaintenance::factory()->create([
        'asset_id' => $this->assetB->id, 'supplier_id' => $this->supplierB->id, 'notes' => 'Servis pendingin ruang server',
    ]);
    $this->payload = ['maintenance_type' => 'preventive', 'status' => 'scheduled', 'notes' => 'Penggantian filter'];
});

test('daftar, pencarian, dan urutan hanya memuat perusahaan aktif', function () {
    Sanctum::actingAs(maintenanceScopeUser($this->companyA));

    foreach (['', '&search=Servis', '&sort_by=asset', '&sort_by=supplier', '&asset_id=' . $this->assetA->id] as $query) {
        expect(maintenanceScopeListedIds($query)->all())->toBe([$this->maintenanceA->id]);
    }

    foreach (['&search=FA-2026-0002', '&asset_id=' . $this->assetB->id, '&id=' . $this->maintenanceB->id] as $query) {
        expect(maintenanceScopeListedIds($query))->toBeEmpty();
    }
});

test('ekspor hanya memuat perusahaan aktif, juga saat mencari', function () {
    Excel::fake();
    Sanctum::actingAs(maintenanceScopeUser($this->companyA));

    foreach ([[], ['search' => 'Servis'], ['sort_by' => 'asset']] as $filters) {
        $filename = postJson('/api/asset-maintenances/export', $filters)->assertOk()->json('filename');
        Excel::assertStored(
            'exports/' . $filename,
            'public',
            fn (AssetMaintenanceExport $export): bool => $export->query()->get()->pluck('id')->all() === [$this->maintenanceA->id],
        );
    }
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    $headers = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(maintenanceScopeUser($this->companyA));
    getJson('/api/asset-maintenances', $headers)->assertForbidden();

    Sanctum::actingAs(maintenanceScopeUser($this->companyA, ['view_all_companies']));
    expect(maintenanceScopeListedIds()->all())->toBe([$this->maintenanceA->id])
        ->and(maintenanceScopeListedIds(headers: $headers)->all())->toBe([$this->maintenanceB->id]);
    getJson("/api/asset-maintenances/{$this->maintenanceB->ulid}")->assertForbidden();
    getJson("/api/asset-maintenances/{$this->maintenanceB->ulid}", $headers)->assertOk();
});

test('perawatan perusahaan lain tidak bisa dibaca, diubah, atau dihapus', function () {
    $before = $this->maintenanceB->fresh()->getAttributes();
    $path = "/api/asset-maintenances/{$this->maintenanceB->ulid}";
    Sanctum::actingAs(maintenanceScopeUser($this->companyA));

    foreach ([getJson($path), putJson($path, ['notes' => 'Diubah']), putJson($path, ['status' => 'tidak-dikenal']), deleteJson($path)] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->maintenanceB->fresh()?->getAttributes())->toBe($before);
});

test('perawatan aset yang sudah dihapus tetap milik perusahaan pemiliknya', function () {
    $this->assetB->delete();
    Sanctum::actingAs(maintenanceScopeUser($this->companyA));

    expect(maintenanceScopeListedIds()->all())->toBe([$this->maintenanceA->id]);
    getJson("/api/asset-maintenances/{$this->maintenanceB->ulid}")->assertForbidden();
    postJson('/api/asset-maintenances', [...$this->payload, 'asset_id' => $this->assetB->id])->assertForbidden();
});

test('aset dan pemasok perusahaan lain ditolak saat menambah atau mengubah perawatan', function () {
    $count = AssetMaintenance::query()->count();
    $before = $this->maintenanceA->fresh()->getAttributes();
    $path = "/api/asset-maintenances/{$this->maintenanceA->ulid}";
    Sanctum::actingAs(maintenanceScopeUser($this->companyA));

    foreach ([
        postJson('/api/asset-maintenances', [...$this->payload, 'asset_id' => $this->assetB->id]),
        postJson('/api/asset-maintenances', [...$this->payload, 'asset_id' => $this->assetA->id, 'supplier_id' => $this->supplierB->id]),
        putJson($path, ['asset_id' => $this->assetB->id]),
        putJson($path, ['supplier_id' => $this->supplierB->id]),
        // Payload tidak lengkap: penolakan perusahaan harus mendahului validasi.
        postJson('/api/asset-maintenances', ['asset_id' => $this->assetB->id]),
    ] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(AssetMaintenance::query()->count())->toBe($count)
        ->and($this->maintenanceA->fresh()->getAttributes())->toBe($before);
});

test('id perusahaan lain yang berbentuk tidak wajar ditolak, id yang tidak ada dijawab validasi', function () {
    $count = AssetMaintenance::query()->count();
    $payload = [...$this->payload, 'asset_id' => $this->assetA->id];
    Sanctum::actingAs(maintenanceScopeUser($this->companyA));

    foreach (['asset_id' => $this->assetB->id, 'supplier_id' => $this->supplierB->id] as $key => $id) {
        // MariaDB membaca "05" dan "5.0" sebagai 5, jadi bentuk ini tidak boleh melewati pemeriksaan perusahaan.
        foreach (["0{$id}", "{$id}.0", [$id]] as $value) {
            postJson('/api/asset-maintenances', [...$payload, $key => $value])->assertForbidden();
        }

        postJson('/api/asset-maintenances', [...$payload, $key => 999999])
            ->assertUnprocessable()->assertJsonValidationErrors([$key]);
    }

    expect(AssetMaintenance::query()->count())->toBe($count);
});

test('perusahaan kedua tetap bisa mencatat dan mengubah perawatan asetnya sendiri', function () {
    Sanctum::actingAs(maintenanceScopeUser($this->companyB));

    postJson('/api/asset-maintenances', [...$this->payload, 'asset_id' => $this->assetB->id, 'supplier_id' => $this->supplierB->id])
        ->assertCreated()->assertJsonPath('data.asset_id', $this->assetB->id);
    putJson("/api/asset-maintenances/{$this->maintenanceB->ulid}", ['notes' => 'Selesai diperiksa'])->assertOk();

    expect($this->maintenanceB->fresh()->notes)->toBe('Selesai diperiksa');
});

test('pemasok lama tanpa perusahaan dianggap milik perusahaan default', function () {
    Supplier::query()->whereKey($this->supplierA->id)->update(['company_id' => null]);

    Sanctum::actingAs(maintenanceScopeUser($this->companyB));
    postJson('/api/asset-maintenances', [...$this->payload, 'asset_id' => $this->assetB->id, 'supplier_id' => $this->supplierA->id])
        ->assertForbidden();

    Sanctum::actingAs(maintenanceScopeUser($this->companyA));
    postJson('/api/asset-maintenances', [...$this->payload, 'asset_id' => $this->assetA->id, 'supplier_id' => $this->supplierA->id])
        ->assertCreated();
});

<?php

use App\Exports\AssetLocationExport;
use App\Models\AssetLocation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('asset-locations');

/**
 * @param  array<int, string>  $extraPermissions
 */
function locationScopeUser(Company $company, array $extraPermissions = []): User
{
    return createCompanyUser($company, [
        'asset_location', 'asset_location.create', 'asset_location.edit', 'asset_location.delete', ...$extraPermissions,
    ]);
}

/**
 * @param  array<string, string>  $headers
 */
function locationScopeListedIds(string $query = '', array $headers = []): Collection
{
    return collect(getJson('/api/asset-locations?per_page=100' . $query, $headers)->assertOk()->json('data'))->pluck('id');
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $this->locationA = AssetLocation::factory()->create(['branch_id' => $this->branchA->id, 'code' => 'GD-01', 'name' => 'Gudang Utama']);
    $this->locationB = AssetLocation::factory()->create(['branch_id' => $this->branchB->id, 'code' => 'GD-02', 'name' => 'Gudang Utama']);
});

test('daftar, pencarian, dan urutan hanya memuat perusahaan aktif', function () {
    Sanctum::actingAs(locationScopeUser($this->companyA));

    foreach (['', '&search=Gudang', '&sort_by=branch', '&sort_by=parent', '&branch_id=' . $this->branchA->id] as $query) {
        expect(locationScopeListedIds($query)->all())->toBe([$this->locationA->id]);
    }

    foreach (['&search=GD-02', '&branch_id=' . $this->branchB->id, '&id=' . $this->locationB->id] as $query) {
        expect(locationScopeListedIds($query))->toBeEmpty();
    }
});

test('ekspor hanya memuat perusahaan aktif, juga saat mencari', function () {
    Excel::fake();
    Sanctum::actingAs(locationScopeUser($this->companyA));

    foreach ([[], ['search' => 'Gudang'], ['sort_by' => 'branch'], ['sort_by' => 'parent']] as $filters) {
        $filename = postJson('/api/asset-locations/export', $filters)->assertOk()->json('filename');
        Excel::assertStored(
            'exports/' . $filename,
            'public',
            fn (AssetLocationExport $export): bool => $export->query()->get()->pluck('id')->all() === [$this->locationA->id],
        );
    }
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    $headers = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(locationScopeUser($this->companyA));
    getJson('/api/asset-locations', $headers)->assertForbidden();

    Sanctum::actingAs(locationScopeUser($this->companyA, ['view_all_companies']));
    expect(locationScopeListedIds()->all())->toBe([$this->locationA->id])
        ->and(locationScopeListedIds(headers: $headers)->all())->toBe([$this->locationB->id]);
    getJson("/api/asset-locations/{$this->locationB->ulid}")->assertForbidden();
    getJson("/api/asset-locations/{$this->locationB->ulid}", $headers)->assertOk();
});

test('lokasi perusahaan lain tidak bisa dibaca, diubah, atau dihapus', function () {
    $before = $this->locationB->fresh()->getAttributes();
    $path = "/api/asset-locations/{$this->locationB->ulid}";
    Sanctum::actingAs(locationScopeUser($this->companyA));

    foreach ([getJson($path), putJson($path, ['name' => 'Diubah']), putJson($path, ['name' => '']), deleteJson($path)] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->locationB->fresh()?->getAttributes())->toBe($before);
});

test('cabang dan lokasi induk perusahaan lain ditolak saat menambah atau mengubah lokasi', function () {
    $count = AssetLocation::query()->count();
    $before = $this->locationA->fresh()->getAttributes();
    $path = "/api/asset-locations/{$this->locationA->ulid}";
    $payload = ['branch_id' => $this->branchA->id, 'code' => 'RK-01', 'name' => 'Rak Barat'];
    Sanctum::actingAs(locationScopeUser($this->companyA));

    foreach ([
        postJson('/api/asset-locations', [...$payload, 'branch_id' => $this->branchB->id]),
        postJson('/api/asset-locations', [...$payload, 'parent_id' => $this->locationB->id]),
        putJson($path, ['branch_id' => $this->branchB->id]),
        putJson($path, ['parent_id' => $this->locationB->id]),
        // Payload tidak lengkap: penolakan perusahaan harus mendahului validasi.
        postJson('/api/asset-locations', ['parent_id' => $this->locationB->id]),
    ] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(AssetLocation::query()->count())->toBe($count)
        ->and($this->locationA->fresh()->getAttributes())->toBe($before);
});

test('id perusahaan lain yang berbentuk tidak wajar ditolak, id yang tidak ada dijawab validasi', function () {
    $count = AssetLocation::query()->count();
    $payload = ['branch_id' => $this->branchA->id, 'code' => 'RK-01', 'name' => 'Rak Barat'];
    Sanctum::actingAs(locationScopeUser($this->companyA));

    foreach (['branch_id' => $this->branchB->id, 'parent_id' => $this->locationB->id] as $key => $id) {
        // MariaDB membaca "05" dan "5.0" sebagai 5, jadi bentuk ini tidak boleh melewati pemeriksaan perusahaan.
        foreach (["0{$id}", "{$id}.0"] as $value) {
            postJson('/api/asset-locations', [...$payload, $key => $value])->assertForbidden();
        }

        postJson('/api/asset-locations', [...$payload, $key => 999999])
            ->assertUnprocessable()->assertJsonValidationErrors([$key]);
    }

    expect(AssetLocation::query()->count())->toBe($count);
});

test('perusahaan kedua tetap bisa menambah lokasi di bawah lokasinya sendiri', function () {
    Sanctum::actingAs(locationScopeUser($this->companyB));

    postJson('/api/asset-locations', [
        'branch_id' => $this->branchB->id, 'parent_id' => $this->locationB->id, 'code' => 'RK-01', 'name' => 'Rak Barat',
    ])->assertCreated()->assertJsonPath('data.parent.id', $this->locationB->id);
    putJson("/api/asset-locations/{$this->locationB->ulid}", ['name' => 'Gudang Timur'])->assertOk();

    expect($this->locationB->fresh()->name)->toBe('Gudang Timur');
});

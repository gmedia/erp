<?php

use App\Exports\AssetMovementExport;
use App\Models\Asset;
use App\Models\AssetLocation;
use App\Models\AssetMovement;
use App\Models\Branch;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('asset-movements');

/**
 * @param  array<int, string>  $extraPermissions
 */
function amcsUser(Company $company, array $extraPermissions = []): User
{
    return createCompanyUser($company, [
        'asset_movement', 'asset_movement.create', 'asset_movement.edit', 'asset_movement.delete', ...$extraPermissions,
    ]);
}

/**
 * @param  array<string, string>  $headers
 */
function amcsListedIds(string $query = '', array $headers = []): Collection
{
    return collect(getJson('/api/asset-movements?per_page=100' . $query, $headers)->assertOk()->json('data'))->pluck('id');
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $this->assetA = Asset::factory()->create(['branch_id' => $this->branchA->id, 'status' => 'active']);
    $this->assetB = Asset::factory()->create(['branch_id' => $this->branchB->id, 'status' => 'active']);
    $this->movementA = AssetMovement::factory()->create([
        'asset_id' => $this->assetA->id, 'movement_type' => 'transfer', 'reference' => 'MV-2026-0001', 'notes' => 'Pindah gudang',
    ]);
    $this->movementB = AssetMovement::factory()->create([
        'asset_id' => $this->assetB->id, 'movement_type' => 'transfer', 'reference' => 'MV-2026-0002', 'notes' => 'Pindah gudang',
    ]);
});

test('daftar, pencarian, dan ekspor hanya memuat perusahaan aktif', function () {
    Excel::fake();
    Sanctum::actingAs(amcsUser($this->companyA));

    expect(amcsListedIds()->all())->toBe([$this->movementA->id])
        ->and(amcsListedIds('&search=MV-2026-0002'))->toBeEmpty();

    foreach ([[], ['search' => 'Pindah gudang']] as $filters) {
        $filename = postJson('/api/asset-movements/export', $filters)->assertOk()->json('filename');
        Excel::assertStored(
            'exports/' . $filename,
            'public',
            fn (AssetMovementExport $export): bool => $export->query()->pluck('id')->all() === [$this->movementA->id],
        );
    }
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    Sanctum::actingAs(amcsUser($this->companyA, ['view_all_companies']));

    expect(amcsListedIds()->all())->toBe([$this->movementA->id])
        ->and(amcsListedIds(headers: ['X-Company-Id' => (string) $this->companyB->id])->all())->toBe([$this->movementB->id]);
});

test('riwayat aset yang sudah dihapus tetap terlihat oleh perusahaan pemiliknya saja', function () {
    $this->assetA->delete();
    $this->assetB->delete();
    Sanctum::actingAs(amcsUser($this->companyA));

    expect(amcsListedIds()->all())->toBe([$this->movementA->id]);
    getJson("/api/asset-movements/{$this->movementB->ulid}")->assertForbidden();
});

test('perpindahan perusahaan lain tidak bisa dibaca, diubah, atau dihapus', function () {
    $before = $this->movementB->fresh()->getAttributes();
    $path = "/api/asset-movements/{$this->movementB->ulid}";
    Sanctum::actingAs(amcsUser($this->companyA));

    foreach ([getJson($path), putJson($path, ['moved_at' => '2026-02-01', 'notes' => 'Diubah']), putJson($path, []), deleteJson($path)] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->movementB->fresh()?->getAttributes())->toBe($before);
});

test('aset perusahaan lain tidak bisa dilepas', function () {
    $movements = AssetMovement::query()->count();
    $journals = JournalEntry::query()->count();
    Sanctum::actingAs(amcsUser($this->companyA));

    // MariaDB membaca "05" sebagai 5, jadi bentuk ini tidak boleh melewati pemeriksaan perusahaan.
    foreach ([$this->assetB->id, "0{$this->assetB->id}"] as $assetId) {
        postJson('/api/asset-movements', [
            'asset_id' => $assetId,
            'movement_type' => 'dispose',
            'moved_at' => '2026-02-01',
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->assetB->fresh()->status)->toBe('active')
        ->and(AssetMovement::query()->count())->toBe($movements)
        ->and(JournalEntry::query()->count())->toBe($journals);
});

test('aset sendiri tidak bisa dipindahkan ke cabang, lokasi, atau karyawan perusahaan lain', function () {
    $locationB = AssetLocation::factory()->create(['branch_id' => $this->branchB->id]);
    $employeeB = createCompanyUser($this->companyB)->employee;
    Sanctum::actingAs(amcsUser($this->companyA));
    $payload = ['asset_id' => $this->assetA->id, 'moved_at' => '2026-02-01'];

    postJson('/api/asset-movements', [...$payload, 'movement_type' => 'transfer', 'to_branch_id' => $this->branchB->id])
        ->assertForbidden();
    postJson('/api/asset-movements', [...$payload, 'movement_type' => 'transfer', 'to_location_id' => $locationB->id])
        ->assertForbidden();
    postJson('/api/asset-movements', [...$payload, 'movement_type' => 'assign', 'to_employee_id' => $employeeB->id])
        ->assertForbidden();

    expect($this->assetA->fresh()->branch_id)->toBe($this->branchA->id)
        ->and(AssetMovement::query()->where('asset_id', $this->assetA->id)->count())->toBe(1);
});

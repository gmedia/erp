<?php

use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\VehicleUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('vehicle-loans');

function vucsAsset(Company $company): Asset
{
    return Asset::factory()->create([
        'branch_id' => Branch::factory()->create(['company_id' => $company->id])->id,
    ]);
}

/**
 * @return array<string, mixed>
 */
function vucsPayload(mixed $assetId): array
{
    return ['asset_id' => $assetId, 'plate_number' => 'B 1234 XYZ', 'vehicle_type' => 'car', 'is_active' => true];
}

/**
 * @param  array<string, string>  $headers
 */
function vucsListedIds(array $headers = []): Collection
{
    return collect(getJson('/api/vehicle-units', $headers)->assertOk()->json('data'))->pluck('id');
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->unitA = VehicleUnit::factory()->create(['asset_id' => vucsAsset($this->companyA)->id]);
    $this->unitB = VehicleUnit::factory()->create(['asset_id' => vucsAsset($this->companyB)->id]);
});

test('daftar kendaraan hanya memuat perusahaan aktif', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master']));
    expect(vucsListedIds()->all())->toBe([$this->unitA->id]);

    Sanctum::actingAs(createCompanyUser($this->companyB, ['vehicle_loan.master']));
    expect(vucsListedIds()->all())->toBe([$this->unitB->id]);
});

test('pemegang view_all_companies melihat dan mengelola kendaraan perusahaan yang dipilih saja', function () {
    $freeAssetB = vucsAsset($this->companyB);
    $headers = ['X-Company-Id' => (string) $this->companyB->id];
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master', 'view_all_companies']));

    expect(vucsListedIds()->all())->toBe([$this->unitA->id])
        ->and(vucsListedIds($headers)->all())->toBe([$this->unitB->id]);

    getJson("/api/vehicle-units/{$this->unitB->ulid}")->assertForbidden();
    getJson("/api/vehicle-units/{$this->unitB->ulid}", $headers)->assertOk();
    getJson("/api/vehicle-units/{$this->unitA->ulid}", $headers)->assertForbidden();
    postJson('/api/vehicle-units', vucsPayload($freeAssetB->id), $headers)->assertCreated();
});

test('kendaraan perusahaan lain tidak bisa dibaca, diubah, atau dihapus', function () {
    $before = $this->unitB->fresh()->getAttributes();
    $path = "/api/vehicle-units/{$this->unitB->ulid}";
    $valid = vucsPayload(vucsAsset($this->companyA)->id);
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master']));

    foreach ([getJson($path), putJson($path, $valid), putJson($path, []), deleteJson($path)] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->unitB->fresh()?->getAttributes())->toBe($before);
});

test('aset perusahaan lain tidak bisa dijadikan kendaraan', function () {
    $assetB = vucsAsset($this->companyB);
    $before = $this->unitA->fresh()->getAttributes();
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master']));

    foreach ([
        postJson('/api/vehicle-units', vucsPayload($assetB->id)),
        postJson('/api/vehicle-units', ['asset_id' => $assetB->id]),
        putJson("/api/vehicle-units/{$this->unitA->ulid}", vucsPayload($assetB->id)),
    ] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(VehicleUnit::query()->where('asset_id', $assetB->id)->exists())->toBeFalse()
        ->and($this->unitA->fresh()->getAttributes())->toBe($before);

    postJson('/api/vehicle-units', vucsPayload(vucsAsset($this->companyA)->id))->assertCreated();
});

test('id aset perusahaan lain yang berbentuk tidak wajar ditolak, id yang tidak ada dijawab validasi', function () {
    $assetB = vucsAsset($this->companyB);
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master']));

    $path = "/api/vehicle-units/{$this->unitA->ulid}";

    // MariaDB membaca "05" dan "5.0" sebagai 5, jadi bentuk ini tidak boleh melewati pemeriksaan perusahaan.
    foreach (['0' . $assetB->id, $assetB->id . '.0', [$assetB->id]] as $assetId) {
        postJson('/api/vehicle-units', vucsPayload($assetId))->assertForbidden();
        putJson($path, vucsPayload($assetId))->assertForbidden();
    }

    postJson('/api/vehicle-units', vucsPayload(999999))->assertUnprocessable()->assertJsonValidationErrors('asset_id');
    putJson($path, vucsPayload(999999))->assertUnprocessable()->assertJsonValidationErrors('asset_id');

    expect(VehicleUnit::query()->where('asset_id', $assetB->id)->exists())->toBeFalse();
});

test('kendaraan dari aset yang sudah dihapus tetap milik perusahaan asetnya', function () {
    $this->unitA->asset->delete();
    $this->unitB->asset->delete();
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master']));

    expect(vucsListedIds()->all())->toBe([$this->unitA->id]);
    getJson("/api/vehicle-units/{$this->unitA->ulid}")->assertOk();
    getJson("/api/vehicle-units/{$this->unitB->ulid}")->assertForbidden();
});

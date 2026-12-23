<?php

namespace Tests\Feature\AssetMaintenances;

use App\Models\Asset;
use App\Models\AssetMaintenance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('asset-maintenances');

beforeEach(function () {
    $user = createTestUserWithPermissions(['asset_maintenance']);
    actingAs($user);
});

test('it can export asset maintenances', function () {
    Carbon::setTestNow('2023-01-01 00:00:00');

    AssetMaintenance::factory()->count(3)->create();

    Excel::fake();

    $response = postJson('/api/asset-maintenances/export');

    $response->assertOk();

    Excel::assertStored('exports/asset-maintenances-export-2023-01-01-00-00-00.xlsx', 'public');
});

test('export still lists maintenances of a deleted asset (#1936)', function () {
    Storage::fake('public');
    $asset = Asset::factory()->create(['asset_code' => 'FA-2026-0102', 'name' => 'Pendingin Ruang Server']);
    AssetMaintenance::factory()->create(['asset_id' => $asset->id]);
    $asset->delete();

    // Tanpa Excel::fake(): kegagalannya terjadi saat baris dipetakan ke berkas.
    $filename = postJson('/api/asset-maintenances/export')->assertOk()->json('filename');
    $rows = IOFactory::load(Storage::disk('public')->path('exports/' . $filename))->getActiveSheet()->toArray();

    expect($rows)->toHaveCount(2)
        ->and($rows[1][1])->toBe('FA-2026-0102')
        ->and($rows[1][2])->toBe('Pendingin Ruang Server');
});

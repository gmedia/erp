<?php

use App\Http\Resources\Assets\AssetResource;
use App\Models\Asset;
use App\Models\FiscalYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesTestUserWithPermissions;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class, CreatesTestUserWithPermissions::class)->group('vehicle-loans');

beforeEach(function () {
    $user = $this->createTestUserWithPermissions(['vehicle_loan']);
    Sanctum::actingAs($user, ['*']);
});

it('mobile config exposes deep link scheme, deep link paths, and web paths', function () {
    config([
        'vehicle_loan.deep_link_scheme' => 'perusahaan.contoh',
        'vehicle_loan.deep_link_paths' => [
            'request' => '/vehicle-loans/request',
            'pickup' => '/vehicle-loans/pickup',
            'return' => '/vehicle-loans/return',
            'security' => '/vehicle-loans/security',
        ],
    ]);

    getJson('/api/vehicle-loans/mobile-config')
        ->assertOk()
        ->assertJsonPath('deep_link_scheme', 'perusahaan.contoh')
        ->assertJsonPath('deep_link_paths.request', '/vehicle-loans/request')
        ->assertJsonPath('deep_link_paths.security', '/vehicle-loans/security')
        ->assertJsonPath('web_paths.return', '/vehicle-loans/return')
        ->assertJsonStructure([
            'public_base_url',
            'deep_link_scheme',
            'deep_link_paths',
            'web_paths',
            'qr_paths',
            'photo_max_mb',
        ]);
});

it('asset resource exposes a deep link built from the same scheme', function () {
    config(['vehicle_loan.deep_link_scheme' => 'perusahaan.contoh']);

    FiscalYear::factory()->create(['status' => 'open']);
    $asset = Asset::factory()->create();

    $data = (new AssetResource($asset))->resolve();

    expect($data['qrcode_deep_link'])->toBe('perusahaan.contoh://assets/' . $asset->ulid);
    expect($data['qrcode_url'])->toBe(config('app.endpoint') . '/assets/' . $asset->ulid);
});

it('returns no deep link when the app scheme is not configured', function () {
    config(['vehicle_loan.deep_link_scheme' => null]);

    getJson('/api/vehicle-loans/mobile-config')
        ->assertOk()
        ->assertJsonPath('deep_link_scheme', null);

    FiscalYear::factory()->create(['status' => 'open']);
    $asset = Asset::factory()->create();

    $data = (new AssetResource($asset))->resolve();

    expect($data['qrcode_deep_link'])->toBeNull();
});

it('asset profile response carries qrcode_deep_link', function () {
    FiscalYear::factory()->create(['status' => 'open']);
    $user = createTestUserWithPermissions(['asset', 'asset_profile', 'asset_movement']);
    Sanctum::actingAs($user, ['*']);

    config(['vehicle_loan.deep_link_scheme' => 'perusahaan.contoh']);
    $asset = Asset::factory()->create();

    getJson("/api/assets/{$asset->ulid}/profile")
        ->assertOk()
        ->assertJsonPath('asset.data.qrcode_deep_link', 'perusahaan.contoh://assets/' . $asset->ulid);
});

<?php

use App\Models\DeviceToken;
use App\Models\MobileAppRelease;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;

uses(RefreshDatabase::class)->group('ulid');

function mobileMasterRelease(array $overrides = []): MobileAppRelease
{
    static $sequence = 100;
    $sequence++;

    return MobileAppRelease::create($overrides + [
        'version_name' => "2.0.{$sequence}",
        'version_code' => $sequence,
        'min_supported_version_code' => 1,
        'notes' => 'Perbaikan stabilitas aplikasi.',
        'file_path' => "mobile-app-releases/{$sequence}.apk",
        'file_size' => 1024,
        'sha256' => hash('sha256', (string) $sequence),
        'is_active' => false,
    ]);
}

foreach (['device_tokens' => DeviceToken::class, 'mobile_app_releases' => MobileAppRelease::class] as $table => $model) {
    test("kolom ulid {$table} NOT NULL + UNIQUE dan terisi 26 karakter lowercase", function () use ($table, $model) {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeFalse()
            ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

        $record = $model === DeviceToken::class ? DeviceToken::factory()->create() : mobileMasterRelease();

        expect($record->ulid)->toBeString()->toHaveLength(26)
            ->and($record->ulid)->toBe(strtolower($record->ulid))
            ->and($record->getRouteKeyName())->toBe('ulid');
    });
}

test('device token: store memuat id + ulid dan destroy menerima ulid', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['*']);

    $created = $this->postJson('/api/device-tokens', ['token' => 'fcm-ulid-1', 'platform' => 'android'])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'ulid']]);

    $ulid = $created->json('data.ulid');

    getJson('/api/device-tokens')->assertOk()->assertJsonPath('data.0.ulid', $ulid);

    deleteJson("/api/device-tokens/{$ulid}")->assertNoContent();

    expect(DeviceToken::query()->where('ulid', $ulid)->exists())->toBeFalse();
});

test('device token: fallback numerik nonaktif menolak id numerik 404 dan ulid tetap bekerja', function () {
    config(['ulid.numeric_route_fallback' => false]);
    $user = User::factory()->create();
    $token = DeviceToken::factory()->create(['user_id' => $user->id]);
    Sanctum::actingAs($user, ['*']);

    deleteJson("/api/device-tokens/{$token->id}")->assertNotFound();
    expect(DeviceToken::query()->whereKey($token->id)->exists())->toBeTrue();

    deleteJson("/api/device-tokens/{$token->ulid}")->assertNoContent();
});

test('device token: fallback numerik aktif tetap melayani id numerik selama transisi', function () {
    config(['ulid.numeric_route_fallback' => true]);
    $user = User::factory()->create();
    $token = DeviceToken::factory()->create(['user_id' => $user->id]);
    Sanctum::actingAs($user, ['*']);

    deleteJson("/api/device-tokens/{$token->id}")->assertNoContent();
});

test('device token: milik user lain ditolak 403 via ulid maupun id numerik', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $token = DeviceToken::factory()->create(['user_id' => $owner->id]);
    Sanctum::actingAs($intruder, ['*']);

    deleteJson("/api/device-tokens/{$token->ulid}")->assertForbidden();
    deleteJson("/api/device-tokens/{$token->id}")->assertForbidden();

    expect(DeviceToken::query()->whereKey($token->id)->exists())->toBeTrue();
});

test('device token: ulid tidak dikenal 404 dan token rahasia tidak bocor', function () {
    $user = User::factory()->create();
    DeviceToken::factory()->create(['user_id' => $user->id, 'token' => 'rahasia-fcm-token']);
    Sanctum::actingAs($user, ['*']);

    deleteJson('/api/device-tokens/01arz3ndektsv4rrffq69g5fav')->assertNotFound();

    expect(getJson('/api/device-tokens')->assertOk()->getContent())->not->toContain('rahasia-fcm-token');
});

test('mobile app release: index dan resource memuat id + ulid', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['mobile_app_release']), ['*']);
    $release = mobileMasterRelease();

    getJson('/api/mobile-app-releases?per_page=100')
        ->assertOk()
        ->assertJsonFragment(['id' => $release->id, 'ulid' => $release->ulid]);
});

test('mobile app release: activate dan deactivate menerima ulid', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['mobile_app_release']), ['*']);
    $release = mobileMasterRelease();

    patchJson("/api/mobile-app-releases/{$release->ulid}/activate")
        ->assertOk()
        ->assertJsonPath('data.ulid', $release->ulid)
        ->assertJsonPath('data.is_active', true);

    getJson('/api/mobile-app')->assertOk()->assertJsonPath('data.ulid', $release->ulid);

    patchJson("/api/mobile-app-releases/{$release->ulid}/deactivate")
        ->assertOk()
        ->assertJsonPath('data.is_active', false);
});

test('mobile app release: fallback numerik nonaktif menolak id numerik 404', function () {
    config(['ulid.numeric_route_fallback' => false]);
    Sanctum::actingAs(createTestUserWithPermissions(['mobile_app_release']), ['*']);
    $release = mobileMasterRelease();

    patchJson("/api/mobile-app-releases/{$release->id}/activate")->assertNotFound();
    expect($release->fresh()->is_active)->toBeFalse();

    patchJson("/api/mobile-app-releases/{$release->ulid}/activate")->assertOk();
});

test('mobile app release: fallback numerik aktif tetap melayani id numerik selama transisi', function () {
    config(['ulid.numeric_route_fallback' => true]);
    Sanctum::actingAs(createTestUserWithPermissions(['mobile_app_release']), ['*']);
    $release = mobileMasterRelease();

    patchJson("/api/mobile-app-releases/{$release->id}/activate")
        ->assertOk()
        ->assertJsonPath('data.ulid', $release->ulid);
});

test('mobile app release: tanpa permission mobile_app_release ditolak 403 pada ulid', function () {
    Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
    $release = mobileMasterRelease();

    patchJson("/api/mobile-app-releases/{$release->ulid}/activate")->assertForbidden();
    patchJson("/api/mobile-app-releases/{$release->ulid}/deactivate")->assertForbidden();
    getJson('/api/mobile-app-releases')->assertForbidden();

    expect($release->fresh()->is_active)->toBeFalse();
});

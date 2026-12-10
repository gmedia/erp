<?php

use App\Models\Asset;
use App\Models\Pipeline;
use App\Models\PipelineState;
use App\Support\Database\NotificationTargetUrlUlidMigrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('ulid');

function insertNotificationWithTargetUrl(string $targetUrl): string
{
    $id = (string) Str::uuid();

    DB::table('notifications')->insert([
        'id' => $id,
        'type' => 'App\\Notifications\\GenericAppNotification',
        'notifiable_type' => 'App\\Models\\User',
        'notifiable_id' => 1,
        'data' => json_encode(['event_key' => 'approval.created', 'target_url' => $targetUrl], JSON_UNESCAPED_SLASHES),
        'dedupe_key' => 'ulid-foundation-' . $id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

function notificationTargetUrl(string $id): ?string
{
    $data = json_decode((string) DB::table('notifications')->where('id', $id)->value('data'), true);

    return $data['target_url'] ?? null;
}

test('migrator mengonversi target_url numerik ke ULID secara idempoten', function () {
    $asset = Asset::factory()->create();
    $id = insertNotificationWithTargetUrl("/assets/{$asset->id}");

    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(1)
        ->and(notificationTargetUrl($id))->toBe("/assets/{$asset->ulid}");

    // Jalan kedua: tidak ada yang berubah.
    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(0)
        ->and(notificationTargetUrl($id))->toBe("/assets/{$asset->ulid}");
});

test('migrator mempertahankan query string dan hash', function () {
    $asset = Asset::factory()->create();
    $id = insertNotificationWithTargetUrl("/assets/{$asset->id}?tab=approval#top");

    NotificationTargetUrlUlidMigrator::migrate(1);

    expect(notificationTargetUrl($id))->toBe("/assets/{$asset->ulid}?tab=approval#top");
});

test('migrator mengabaikan URL ber-ULID, entitas terhapus, path tak dikenal, dan tabel tanpa kolom ulid', function () {
    $asset = Asset::factory()->create();
    $ulidUrl = "/assets/{$asset->ulid}";
    $missingUrl = '/assets/99999999';
    $unknownUrl = '/unknown-module/5';
    $noUlidTableUrl = '/ulid-foundation-probes/7';

    Schema::create('ulid_foundation_probes', function ($table) {
        $table->id();
    });
    DB::table('ulid_foundation_probes')->insert(['id' => 7]);

    $ids = collect([$ulidUrl, $missingUrl, $unknownUrl, $noUlidTableUrl, '/'])
        ->mapWithKeys(fn (string $url) => [$url => insertNotificationWithTargetUrl($url)]);

    // Path probe tidak terdaftar di peta, jadi tidak pernah dikonversi walau tabelnya ada.
    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(0);

    foreach ($ids as $url => $id) {
        expect(notificationTargetUrl($id))->toBe($url);
    }

    Schema::drop('ulid_foundation_probes');
});

test('migrator melewati tabel peta yang belum punya kolom ulid', function () {
    $table = 'ulid_foundation_probes_two';
    Schema::create($table, function ($t) {
        $t->id();
    });

    expect(Schema::hasColumn($table, 'ulid'))->toBeFalse()
        ->and(NotificationTargetUrlUlidMigrator::convert('/not-mapped/1'))->toBeNull();

    Schema::drop($table);
});

describe('entity-states numeric fallback guard', function () {
    beforeEach(function () {
        $pipeline = Pipeline::factory()->create([
            'code' => 'asset_ulid_foundation',
            'entity_type' => Asset::class,
            'is_active' => true,
        ]);
        PipelineState::factory()->create([
            'pipeline_id' => $pipeline->id,
            'code' => 'draft',
            'type' => 'initial',
            'sort_order' => 0,
        ]);

        Sanctum::actingAs(createTestUserWithPermissions(['pipeline']), ['*']);
        $this->asset = Asset::factory()->create();
    });

    test('id numerik diterima saat fallback aktif', function () {
        config(['ulid.numeric_route_fallback' => true]);

        getJson("/api/entity-states/asset/{$this->asset->id}")->assertSuccessful();
    });

    test('id numerik ditolak 404 saat fallback nonaktif, ULID tetap diterima', function () {
        config(['ulid.numeric_route_fallback' => false]);

        getJson("/api/entity-states/asset/{$this->asset->id}")->assertNotFound();
        getJson("/api/entity-states/asset/{$this->asset->ulid}")->assertSuccessful();
    });
});

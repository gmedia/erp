<?php

use App\Models\Menu;
use App\Models\Permission;
use App\Models\Setting;
use App\Support\I18n\LocaleCatalog;
use App\Support\LocaleJsonTranslator;
use Database\Seeders\SettingSampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('auth');

test('me endpoint keeps backward-compatible bootstrap payload with translations version and no-store', function () {
    $this->seed(SettingSampleDataSeeder::class);

    $user = createTestUserWithPermissions(['warehouse']);
    Sanctum::actingAs($user, ['*']);

    $response = getJson('/api/me')->assertOk();
    $payload = $response->json();

    expect(array_keys($payload))->toEqualCanonicalizing([
        'user',
        'employee',
        'companyName',
        'companyLogoUrl',
        'themePreset',
        'regionalSettings',
        'contextualHelpEnabled',
        'menus',
        'pendingApprovalsCount',
        'translations_version',
        'translations',
        'locale',
    ])
        ->and($payload['locale'])->toBe('en')
        ->and($payload['translations_version'])->toBe(LocaleCatalog::version('en'))
        ->and($payload['translations'])->toBeArray()->not->toBeEmpty()
        ->and($payload['user'])->toHaveKey('id')
        ->and($payload['employee']['permissions'])->toBeArray()
        ->and($payload['employee']['permissions'][0]['name'])->toBe('warehouse')
        ->and($payload['employee']['permissions'][0])->not->toHaveKey('pivot')
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
});

test('me endpoint supports opt-in slim translations via header or query', function () {
    $this->seed(SettingSampleDataSeeder::class);

    $user = createTestUserWithPermissions(['warehouse']);
    Sanctum::actingAs($user, ['*']);

    $full = getJson('/api/me')->assertOk();
    $fullSize = strlen((string) $full->getContent());

    $variants = [
        getJson('/api/me', ['X-Include-Translations' => '0'])->assertOk(),
        getJson('/api/me', ['X-Include-Translations' => 'false'])->assertOk(),
        getJson('/api/me?include_translations=0')->assertOk(),
        getJson('/api/me?include_translations=false')->assertOk(),
    ];

    foreach ($variants as $slim) {
        $payload = $slim->json();

        expect($payload)->not->toHaveKey('translations')
            ->and($payload['translations_version'])->toBe(LocaleCatalog::version($payload['locale']))
            ->and($payload['locale'])->toBe($full->json('locale'))
            ->and(strlen((string) $slim->getContent()))->toBeLessThan($fullSize / 2);
    }

    expect(getJson('/api/me', ['X-Include-Translations' => '1'])->assertOk()->json())->toHaveKey('translations')
        ->and(getJson('/api/me?include_translations=true')->assertOk()->json())->toHaveKey('translations');
});

test('locale translations endpoint emits content-hashed locale etags and handles conditional requests', function () {
    LocaleCatalog::clearCache();

    $en = getJson('/api/locale/translations', ['X-Locale' => 'en'])->assertOk();
    $id = getJson('/api/locale/translations', ['X-Locale' => 'id'])->assertOk();

    $enEtag = (string) $en->headers->get('ETag');
    $idEtag = (string) $id->headers->get('ETag');
    $enVersion = LocaleCatalog::version('en');
    $idVersion = LocaleCatalog::version('id');

    expect($enEtag)->toBe('"en-' . $enVersion . '"')
        ->and($idEtag)->toBe('"id-' . $idVersion . '"')
        ->and($enVersion)->toMatch('/^[a-f0-9]{16}$/')
        ->and($enVersion)->not->toBe($idVersion)
        ->and($en->json('locale'))->toBe('en')
        ->and($en->json('version'))->toBe($enVersion)
        ->and($en->json('translations_version'))->toBe($enVersion)
        ->and($en->json('translations.auth.login'))->toBe('Log in')
        ->and($id->json('locale'))->toBe('id')
        ->and($id->json('version'))->toBe($idVersion)
        ->and($id->json('translations_version'))->toBe($idVersion)
        ->and($id->json('translations.auth.login'))->toBe('Masuk')
        ->and($en->headers->get('Vary'))->toContain('X-Locale')->toContain('Accept-Language')
        ->and($id->headers->get('Vary'))->toContain('X-Locale')->toContain('Accept-Language')
        ->and($en->headers->get('Cache-Control'))->toContain('public')->toContain('no-cache')
        ->and($id->headers->get('Cache-Control'))->toContain('public')->toContain('no-cache');

    $notModified = getJson('/api/locale/translations', [
        'X-Locale' => 'id',
        'If-None-Match' => $idEtag,
    ]);
    $notModified->assertStatus(304);

    expect($notModified->getContent())->toBe('')
        ->and((string) $notModified->headers->get('ETag'))->toBe($idEtag)
        ->and($notModified->headers->get('Vary'))->toContain('X-Locale')->toContain('Accept-Language')
        ->and($notModified->headers->get('Cache-Control'))->toContain('public')->toContain('no-cache');

    $crossLocale = getJson('/api/locale/translations', [
        'X-Locale' => 'id',
        'If-None-Match' => $enEtag,
    ])->assertOk();

    expect($crossLocale->json('locale'))->toBe('id')
        ->and($crossLocale->json('translations.auth.login'))->toBe('Masuk')
        ->and((string) $crossLocale->headers->get('ETag'))->toBe($idEtag);

    $repeatEn = getJson('/api/locale/translations', ['X-Locale' => 'en'])->assertOk();
    expect((string) $repeatEn->headers->get('ETag'))->toBe($enEtag);
});

test('warm me endpoint executes at most five SQL queries', function () {
    $this->seed(SettingSampleDataSeeder::class);

    $permission = Permission::factory()->create(['name' => 'perf_probe_perm', 'display_name' => 'Perf Probe']);
    $menu = Menu::factory()->create([
        'name' => 'warehouse_menu',
        'display_name' => 'Warehouse',
        'icon' => 'Warehouse',
        'url' => 'warehouses',
    ]);
    $menu->permissions()->sync([$permission->id]);

    $user = createTestUserWithPermissions(['perf_probe_perm']);
    Sanctum::actingAs($user, ['*']);

    $warm = getJson('/api/me')->assertOk();
    expect($warm->json('translations'))->toBeArray()->not->toBeEmpty()
        ->and(collect($warm->json('menus'))->pluck('name')->all())->toContain('warehouse_menu');

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        getJson('/api/me')->assertOk();
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect(count($queries))->toBeGreaterThan(0)->toBeLessThanOrEqual(5);
});

test('setting writes invalidate shared cache immediately and rolled back transactions do not poison it', function () {
    Setting::query()->updateOrCreate(
        ['key' => 'company_name'],
        ['group' => 'general', 'value' => 'Perusahaan Awal', 'type' => 'string'],
    );
    Setting::query()->updateOrCreate(
        ['key' => 'theme_preset'],
        ['group' => 'general', 'value' => 'neutral', 'type' => 'string'],
    );

    $user = createTestUserWithPermissions(['warehouse']);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/me')->assertOk()
        ->assertJsonPath('companyName', 'Perusahaan Awal')
        ->assertJsonPath('themePreset', 'neutral');

    Setting::set('company_name', 'Perusahaan Diperbarui');
    getJson('/api/me')->assertOk()->assertJsonPath('companyName', 'Perusahaan Diperbarui');

    Setting::query()->updateOrCreate(
        ['key' => 'company_name'],
        ['group' => 'general', 'value' => 'Perusahaan Eloquent', 'type' => 'string'],
    );
    getJson('/api/me')->assertOk()->assertJsonPath('companyName', 'Perusahaan Eloquent');

    Setting::set('theme_preset', 'blue');
    getJson('/api/me')->assertOk()->assertJsonPath('themePreset', 'blue');

    try {
        DB::transaction(function (): void {
            Setting::set('company_name', 'Perusahaan Rollback');
            getJson('/api/me')->assertOk()->assertJsonPath('companyName', 'Perusahaan Rollback');

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
        // Expected rollback.
    }

    getJson('/api/me')->assertOk()->assertJsonPath('companyName', 'Perusahaan Eloquent');
});

test('creating and updating a menu immediately reflects in me', function () {
    $user = createTestUserWithPermissions(['warehouse']);
    $permission = Permission::query()->where('name', 'warehouse')->firstOrFail();
    Sanctum::actingAs($user, ['*']);

    $initialNames = collect(getJson('/api/me')->assertOk()->json('menus'))->pluck('name')->all();
    expect($initialNames)->not->toContain('ops_menu');

    $menu = Menu::query()->create([
        'name' => 'ops_menu',
        'display_name' => 'Operations',
        'icon' => 'Settings',
        'url' => 'operations',
        'parent_id' => null,
    ]);
    $menu->permissions()->sync([$permission->id]);

    $created = collect(getJson('/api/me')->assertOk()->json('menus'))->firstWhere('name', 'ops_menu');
    expect($created)->not->toBeNull()
        ->and($created['display_name'])->toBe('Operations')
        ->and($created['url'])->toBe('/operations')
        ->and($created['icon'])->toBe('Settings');

    $menu->update([
        'display_name' => 'Operations Updated',
        'url' => 'operations-v2',
    ]);

    $updated = collect(getJson('/api/me')->assertOk()->json('menus'))->firstWhere('name', 'ops_menu');
    expect($updated)->not->toBeNull()
        ->and($updated['display_name'])->toBe('Operations Updated')
        ->and($updated['url'])->toBe('/operations-v2');
});

test('me endpoint filters menus and permissions per user across consecutive requests', function () {
    $permissionX = Permission::factory()->create(['name' => 'ops_x', 'display_name' => 'Ops X']);
    $permissionY = Permission::factory()->create(['name' => 'ops_y', 'display_name' => 'Ops Y']);
    $menuX = Menu::factory()->create([
        'name' => 'menu_x',
        'display_name' => 'Menu X',
        'icon' => 'List',
        'url' => 'menu-x',
    ]);
    $menuY = Menu::factory()->create([
        'name' => 'menu_y',
        'display_name' => 'Menu Y',
        'icon' => 'List',
        'url' => 'menu-y',
    ]);
    $menuX->permissions()->sync([$permissionX->id]);
    $menuY->permissions()->sync([$permissionY->id]);

    $userA = createTestUserWithPermissions(['ops_x']);
    $userB = createTestUserWithPermissions(['ops_y']);

    Sanctum::actingAs($userA, ['*']);
    $payloadA = getJson('/api/me')->assertOk()->json();

    expect(collect($payloadA['menus'])->pluck('name')->all())->toContain('menu_x')->not->toContain('menu_y')
        ->and(collect($payloadA['employee']['permissions'])->pluck('name')->all())->toContain('ops_x')->not->toContain('ops_y');

    app('auth')->forgetGuards();
    Sanctum::actingAs($userB, ['*']);
    $payloadB = getJson('/api/me')->assertOk()->json();

    expect(collect($payloadB['menus'])->pluck('name')->all())->toContain('menu_y')->not->toContain('menu_x')
        ->and(collect($payloadB['employee']['permissions'])->pluck('name')->all())->toContain('ops_y')->not->toContain('ops_x');

    app('auth')->forgetGuards();
    Sanctum::actingAs($userA, ['*']);
    $payloadA2 = getJson('/api/me')->assertOk()->json();

    expect(collect($payloadA2['menus'])->pluck('name')->all())->toContain('menu_x')->not->toContain('menu_y')
        ->and(collect($payloadA2['employee']['permissions'])->pluck('name')->all())->toContain('ops_x')->not->toContain('ops_y');
});

test('locale catalog version is a deterministic content hash that tracks content changes', function () {
    LocaleCatalog::clearCache();

    $catalog = LocaleCatalog::loadCached('en');
    $expected = substr(hash('sha256', json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''), 0, 16);

    expect(LocaleCatalog::version('en'))->toBe($expected)
        ->and(LocaleCatalog::loadCached('en'))->toBe($catalog);

    $dir = sys_get_temp_dir() . '/locale-catalog-' . bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);

    try {
        file_put_contents($dir . '/en.json', json_encode(['hello' => 'Hello'], JSON_THROW_ON_ERROR));
        $first = LocaleCatalog::version('en', $dir);

        file_put_contents($dir . '/en.json', json_encode(['hello' => 'Hello world'], JSON_THROW_ON_ERROR));
        touch($dir . '/en.json', time() + 5);
        $second = LocaleCatalog::version('en', $dir);

        expect($first)->not->toBe($second);
    } finally {
        LocaleCatalog::clearCache();
        @unlink($dir . '/en.json');
        @rmdir($dir);
    }
});

test('locale json translator replaces both brace and colon placeholders', function () {
    $dir = sys_get_temp_dir() . '/locale-translator-' . bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);
    $original = app()->make('path.lang');

    try {
        file_put_contents($dir . '/en.json', json_encode([
            'greeting' => [
                'brace' => 'Hello {name}',
                'colon' => 'Hi :name',
                'both' => '{name} / :name',
            ],
        ], JSON_THROW_ON_ERROR));

        app()->useLangPath($dir);
        LocaleCatalog::clearCache();

        expect(LocaleJsonTranslator::get('greeting.brace', ['name' => 'Budi'], 'en'))->toBe('Hello Budi')
            ->and(LocaleJsonTranslator::get('greeting.colon', ['name' => 'Siti'], 'en'))->toBe('Hi Siti')
            ->and(LocaleJsonTranslator::get('greeting.both', ['name' => 'Rina'], 'en'))->toBe('Rina / Rina');
    } finally {
        app()->useLangPath($original);
        LocaleCatalog::clearCache();
        @unlink($dir . '/en.json');
        @rmdir($dir);
    }
});

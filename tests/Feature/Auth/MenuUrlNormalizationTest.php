<?php

use App\Http\Resources\MenuResource;
use App\Models\Menu;
use App\Models\Permission;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('auth');

/**
 * @param  array<int, array<string, mixed>>  $menus
 * @return list<array<string, mixed>>
 */
function flattenMenuUrlNormalizationTree(array $menus): array
{
    $flat = [];

    foreach ($menus as $menu) {
        $flat[] = $menu;
        $flat = [...$flat, ...flattenMenuUrlNormalizationTree($menu['children'] ?? [])];
    }

    return $flat;
}

test('menu normalizeUrl normalizes leading slashes and empty values', function () {
    expect(Menu::normalizeUrl(null))->toBeNull()
        ->and(Menu::normalizeUrl(''))->toBeNull()
        ->and(Menu::normalizeUrl('   '))->toBeNull()
        ->and(Menu::normalizeUrl('/'))->toBeNull()
        ->and(Menu::normalizeUrl('///'))->toBeNull()
        ->and(Menu::normalizeUrl('leases'))->toBe('/leases')
        ->and(Menu::normalizeUrl('/leases'))->toBe('/leases')
        ->and(Menu::normalizeUrl('//leases'))->toBe('/leases')
        ->and(Menu::normalizeUrl('finance/kontrabon'))->toBe('/finance/kontrabon')
        ->and(Menu::normalizeUrl('/finance/kontrabon'))->toBe('/finance/kontrabon');
});

test('seeded menus store relative urls and me returns normalized single-slash urls', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(MenuSeeder::class);

    $menus = Menu::query()->get();

    expect($menus)->not->toBeEmpty();

    $invalidStoredUrls = $menus
        ->filter(function (Menu $menu): bool {
            $url = $menu->url;

            if ($url === null) {
                return false;
            }

            return str_starts_with($url, '/')
                || str_ends_with($url, '/')
                || str_contains($url, '//')
                || preg_match('/\s/', $url) === 1
                || str_contains($url, '#')
                || str_contains($url, ':');
        })
        ->map(fn (Menu $menu): string => "{$menu->name}: {$menu->url}")
        ->values()
        ->all();

    expect($invalidStoredUrls)->toBe([]);

    $user = createTestUserWithPermissions();
    $user->employee->permissions()->sync(Permission::query()->pluck('id')->all());
    Sanctum::actingAs($user, ['*']);

    $menuTree = $this->getJson('/api/me')->assertOk()->json('menus');
    $flatMenus = collect(flattenMenuUrlNormalizationTree($menuTree));

    expect($flatMenus)->toHaveCount($menus->count());

    $invalidSerializedUrls = $flatMenus
        ->filter(function (array $menu): bool {
            $url = $menu['url'];

            return $url !== null && preg_match('#^/[a-zA-Z0-9]#', $url) !== 1;
        })
        ->map(fn (array $menu): string => "{$menu['name']}: {$menu['url']}")
        ->values()
        ->all();

    expect($invalidSerializedUrls)->toBe([])
        ->and($flatMenus->pluck('url', 'name')->all())->toMatchArray([
            'accounting-books' => '/accounting-books',
            'itgc-audit' => '/itgc-audit',
            'leases' => '/leases',
        ]);
});

test('legacy slashed menu rows serialize to normalized urls in MenuResource and me', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(MenuSeeder::class);

    $user = createTestUserWithPermissions();
    $user->employee->permissions()->sync(Permission::query()->pluck('id')->all());
    Sanctum::actingAs($user, ['*']);

    $legacyUrls = [
        'leases' => '/leases',
        'itgc-audit' => '//itgc-audit',
        'accounting-books' => '/',
    ];

    foreach ($legacyUrls as $name => $url) {
        Menu::query()->where('name', $name)->firstOrFail()->update(['url' => $url]);
    }

    Menu::clearCatalogCache();

    $expectedUrls = [
        'leases' => '/leases',
        'itgc-audit' => '/itgc-audit',
        'accounting-books' => null,
    ];

    foreach ($expectedUrls as $name => $expectedUrl) {
        $menu = Menu::query()->where('name', $name)->firstOrFail();
        $resource = (new MenuResource($menu))->toArray(request());

        expect($resource['url'])->toBe($expectedUrl);
    }

    $menuTree = $this->getJson('/api/me')->assertOk()->json('menus');
    $urlsByName = collect(flattenMenuUrlNormalizationTree($menuTree))->pluck('url', 'name')->all();

    foreach ($expectedUrls as $name => $expectedUrl) {
        expect($urlsByName)->toHaveKey($name)
            ->and($urlsByName[$name])->toBe($expectedUrl);
    }
});

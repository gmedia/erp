<?php

use App\Http\Controllers\UserGuideController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('user-guide');

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create(), ['*']);
});

test('index returns list of available user guides', function () {
    $response = getJson('/api/user-guide');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'slug',
                    'title',
                    'filename',
                ],
            ],
        ]);

    $slugs = collect($response->json('data'))->pluck('slug')->all();

    expect($slugs)
        ->toContain('accounts-payable')
        ->toContain('accounts-receivable')
        ->toContain('mobile-app')
        ->toContain('mobile-install')
        ->toContain('pipeline');
});

test('index sorts guides by title ascending', function () {
    $response = getJson('/api/user-guide')->assertOk();

    $titles = collect($response->json('data'))->pluck('title')->all();
    $sorted = $titles;
    asort($sorted, SORT_NATURAL | SORT_FLAG_CASE);

    expect($titles)->toBe($sorted);
});

test('show returns guide content with extracted title', function () {
    $response = getJson('/api/user-guide/accounts-payable');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => ['slug', 'title', 'content'],
        ])
        ->assertJsonPath('data.slug', 'accounts-payable');

    $payload = $response->json('data');
    expect($payload['title'])->toBe('Panduan: Utang Usaha');
    expect($payload['content'])->toStartWith('# Panduan: Utang Usaha');
});

test('show returns 404 for non-existent guide', function () {
    getJson('/api/user-guide/does-not-exist')
        ->assertStatus(404)
        ->assertJsonPath('message', 'Guide not found.');
});

test('summary returns overview and steps for an existing guide', function () {
    $response = getJson('/api/user-guide/products/summary');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => ['slug', 'title', 'summary', 'steps'],
        ])
        ->assertJsonPath('data.slug', 'products');

    expect($response->json('data.title'))->toBe('Panduan: Produk')
        ->and($response->json('data.summary'))->toContain('kode unik')
        ->and($response->json('data.steps'))->not->toBeEmpty()
        ->and($response->json('data.steps.0'))->toContain('Tambah');
});

test('summary falls back to the intro when Gambaran Umum is absent', function () {
    $response = getJson('/api/user-guide/audit-logs/summary')->assertOk();

    expect($response->json('data.summary'))->toContain('jejak perubahan');
});

test('summary returns 404 for a non-existent guide', function () {
    getJson('/api/user-guide/does-not-exist/summary')
        ->assertStatus(404)
        ->assertJsonPath('message', 'Guide not found.');
});

test('summary returns a different overview for different report sections', function () {
    $neraca = getJson('/api/user-guide/financial-reports/summary?section=laporan-neraca')->assertOk();
    $labaRugi = getJson('/api/user-guide/financial-reports/summary?section=laporan-laba-rugi')->assertOk();

    expect($neraca->json('data.section'))->toBe('laporan-neraca')
        ->and($labaRugi->json('data.section'))->toBe('laporan-laba-rugi')
        ->and($neraca->json('data.summary'))->toContain('posisi keuangan')
        ->and($labaRugi->json('data.summary'))->toContain('laba bersih')
        ->and($neraca->json('data.summary'))->not->toBe($labaRugi->json('data.summary'));
});

test('summary section returns the numbered steps of that report', function () {
    $response = getJson('/api/user-guide/financial-reports/summary?section=laporan-neraca')->assertOk();

    expect($response->json('data.steps'))->not->toBeEmpty()
        ->and($response->json('data.steps.0'))->toContain('Tahun Fiskal');
});

test('financial reports guide uses the latest UI terminology', function () {
    $content = getJson('/api/user-guide/financial-reports')
        ->assertOk()
        ->json('data.content');

    expect($content)
        ->toContain('**Tahun Fiskal**')
        ->toContain('**Aset**, **Liabilitas**, dan **Ekuitas**')
        ->toContain('**Total Aset**')
        ->toContain('**Total Liabilitas & Ekuitas**')
        ->toContain('**Pendapatan** dan **Beban**')
        ->not->toContain('Fiscal Year')
        ->not->toContain('**Assets**')
        ->not->toContain('**Liabilities**')
        ->not->toContain('**Equity**');
});

test('inventory report guide uses Stok Opname terminology', function () {
    $content = getJson('/api/user-guide/inventory-purchase-asset-reports')
        ->assertOk()
        ->json('data.content');

    expect($content)
        ->toContain('Selisih Stok Opname Persediaan')
        ->toContain('Selisih Stok Opname Aset')
        ->not->toContain('Stock Opname');
});

test('summary falls back to the guide overview when the section is unknown', function () {
    $guide = getJson('/api/user-guide/financial-reports/summary')->assertOk();
    $unknown = getJson('/api/user-guide/financial-reports/summary?section=does-not-exist')->assertOk();

    expect($unknown->json('data.section'))->toBe('does-not-exist')
        ->and($unknown->json('data.summary'))->toBe($guide->json('data.summary'));
});

test('summary returns a different overview for AP and AR report sections', function () {
    $ap = getJson('/api/user-guide/ap-ar-reports/summary?section=laporan-umur-utang')->assertOk();
    $ar = getJson('/api/user-guide/ap-ar-reports/summary?section=laporan-umur-piutang')->assertOk();

    expect($ap->json('data.summary'))->toContain('pemasok')
        ->and($ar->json('data.summary'))->toContain('pelanggan')
        ->and($ap->json('data.summary'))->not->toBe($ar->json('data.summary'));
});

test('page-help anchors panduan subscriptions menemukan section (bukan fallback)', function () {
    $guide = getJson('/api/user-guide/subscriptions/summary')->assertOk()->json('data.summary');
    $map = (string) file_get_contents(base_path('resources/js/lib/page-help-map.ts'));
    $summaries = [];

    foreach (['langganan-pelanggan', 'paket-langganan', 'penagihan-langganan-billing-runs'] as $section) {
        // Anchor di peta bantuan halaman wajib tanpa prefiks angka (sesuai headingSlug()).
        expect($map)->toContain("subscriptions#{$section}'");

        $payload = getJson("/api/user-guide/subscriptions/summary?section={$section}")->assertOk()->json('data');
        $summaries[] = $payload['summary'];

        expect($payload['summary'])->not->toBe($guide);
    }

    expect(array_unique($summaries))->toHaveCount(3);
});

test('page-help anchors panduan advanced-manufacturing menemukan section (bukan fallback)', function () {
    $map = (string) file_get_contents(base_path('resources/js/lib/page-help-map.ts'));
    $sections = [
        'work-centers',
        'bom-routings',
        'capacity-requirements-planning',
        'qc-inspections',
        'subcontract-orders',
        'production-cost-variance',
    ];

    foreach ($sections as $section) {
        expect($map)->toContain("advanced-manufacturing#{$section}'");

        $payload = getJson("/api/user-guide/advanced-manufacturing/summary?section={$section}")
            ->assertOk()
            ->json('data');

        expect($payload['section'])->toBe($section)
            ->and($payload['summary'])->not->toBe('');
    }
});

test('page-help-map anchors have no numeric prefix and match a level-2 headingSlug of the guide', function () {
    $source = (string) file_get_contents(resource_path('js/lib/page-help-map.ts'));
    preg_match_all("/'(?<slug>[a-z0-9-]+)#(?<section>[^']+)'/", $source, $matches, PREG_SET_ORDER);

    expect($matches)->not->toBeEmpty();

    $controller = new ReflectionMethod(UserGuideController::class, 'headingSlug');
    $instance = app(UserGuideController::class);
    $mismatches = [];

    foreach ($matches as $match) {
        $path = base_path("docs/user-guide-{$match['slug']}.md");
        $slugs = [];

        if (is_file($path)) {
            foreach (preg_split('/\R/', (string) file_get_contents($path)) ?: [] as $line) {
                if (preg_match('/^##\s+(.+?)\s*$/', $line, $heading) === 1) {
                    $slugs[] = $controller->invoke($instance, $heading[1]);
                }
            }
        }

        if (preg_match('/^\d/', $match['section']) === 1 || ! in_array($match['section'], $slugs, true)) {
            $mismatches[] = "{$match['slug']}#{$match['section']}";
        }
    }

    expect($mismatches)->toBe([]);
});

test('manufacturing-mrp summary resolves the page-help sections of BOM, production orders and MRP', function () {
    foreach (['bill-of-materials-bom-bertingkat', 'perintah-produksi', 'perencana-mrp'] as $section) {
        $response = getJson("/api/user-guide/manufacturing-mrp/summary?section={$section}")->assertOk();

        expect($response->json('data.section'))->toBe($section)
            ->and($response->json('data.steps'))->not->toBeEmpty();
    }
});

/**
 * Ambil entri peta bantuan halaman dari page-help-map.ts.
 *
 * @return array{exact: array<string, string>, prefix: array<string, string>}
 */
function pageHelpMapEntries(): array
{
    $source = (string) file_get_contents(resource_path('js/lib/page-help-map.ts'));

    preg_match('/const ROUTE_HELP_SLUGS[^{]*\{(.*?)\n\};/s', $source, $exactBlock);
    preg_match('/const PREFIX_HELP_SLUGS[^=]*=\s*\[(.*?)\n\];/s', $source, $prefixBlock);

    preg_match_all("/'(\/[^']*)':\s*'([^']+)'/s", $exactBlock[1] ?? '', $exact, PREG_SET_ORDER);
    preg_match_all("/\[\s*'(\/[^']*)',\s*'([^']+)'\s*,?\s*\]/s", $prefixBlock[1] ?? '', $prefix, PREG_SET_ORDER);

    return [
        'exact' => array_column($exact, 2, 1),
        'prefix' => array_column($prefix, 2, 1),
    ];
}

/**
 * Daftar slug heading level-2 sebuah panduan, atau null bila berkas tidak ada.
 *
 * @return list<string>|null
 */
function userGuideSectionSlugs(string $slug): ?array
{
    $path = base_path("docs/user-guide-{$slug}.md");

    if (! is_file($path)) {
        return null;
    }

    $method = new ReflectionMethod(UserGuideController::class, 'headingSlug');
    $controller = app(UserGuideController::class);
    $slugs = [];

    foreach (preg_split('/\R/', (string) file_get_contents($path)) ?: [] as $line) {
        if (preg_match('/^##\s+(.+?)\s*$/', $line, $heading) === 1) {
            $slugs[] = $method->invoke($controller, $heading[1]);
        }
    }

    return $slugs;
}

/**
 * Extract route paths from JSX `<Route path="...">` and object-style
 * `ModuleRouteDefinition` entries (`path: '...'`).
 *
 * @return list<string>
 */
function extractUserGuideRoutePaths(string $source): array
{
    preg_match_all('/path=["\']([^"\']+)["\']/', $source, $jsx);
    preg_match_all('/\bpath\s*:\s*["\']([^"\']+)["\']/', $source, $object);

    return array_values(array_unique([...$jsx[1], ...$object[1]]));
}

/**
 * Route paths from app-routes.tsx plus sorted drop-in route module files.
 *
 * @return list<string>
 */
function userGuideRoutePaths(): array
{
    $files = [resource_path('js/app-routes.tsx')];
    $moduleFiles = array_values(array_filter(
        glob(resource_path('js/route-modules/modules/*.tsx')) ?: [],
        'is_file',
    ));
    sort($moduleFiles);

    $paths = [];

    foreach ([...$files, ...$moduleFiles] as $file) {
        $paths = [...$paths, ...extractUserGuideRoutePaths((string) file_get_contents($file))];
    }

    return array_values(array_unique($paths));
}

/**
 * Concatenated MenuSeeder source including sorted modular menu files.
 */
function userGuideMenuSeederSource(): string
{
    $sources = [database_path('seeders/MenuSeeder.php')];
    $moduleFiles = array_values(array_filter(
        glob(database_path('seeders/menus/*.php')) ?: [],
        'is_file',
    ));
    sort($moduleFiles);

    return implode("\n", array_map(
        fn (string $file) => (string) file_get_contents($file),
        [...$sources, ...$moduleFiles],
    ));
}

/**
 * @return list<string>
 */
function extractUserGuideMenuUrls(string $source): array
{
    preg_match_all("/'url'\s*=>\s*'([^']+)'/", $source, $matches);

    return array_values(array_unique($matches[1]));
}

test('route path extraction helper reads ModuleRouteDefinition object syntax', function () {
    $source = <<<'TSX'
        export const routes: ModuleRouteDefinition[] = [
            { path: '/cutover-wizard', element: <CutoverWizard /> },
            { path: "/cutover-wizard/:step", element: <Step /> },
        ];
        TSX;

    expect(extractUserGuideRoutePaths($source))
        ->toContain('/cutover-wizard', '/cutover-wizard/:step')
        ->and(extractUserGuideRoutePaths('<Route path="/jsx-route" element={<X />} />'))
        ->toBe(['/jsx-route']);
});

test('menu url extraction helper reads modular menu arrays', function () {
    $source = <<<'PHP'
        return [
            [
                'name' => 'cutover_wizard',
                'display_name' => 'Cutover Wizard',
                'url' => 'cutover-wizard',
                'child' => [
                    ['name' => 'cutover_wizard_step', 'display_name' => 'Step', 'url' => 'cutover-wizard/step', 'child' => []],
                ],
            ],
        ];
        PHP;

    expect(extractUserGuideMenuUrls($source))
        ->toBe(['cutover-wizard', 'cutover-wizard/step']);
});

test('every ROUTE_HELP_SLUGS and PREFIX_HELP_SLUGS entry points to an existing guide and valid anchor', function () {
    $entries = pageHelpMapEntries();

    expect($entries['exact'])->not->toBeEmpty()
        ->and($entries['prefix'])->not->toBeEmpty();

    $problems = [];

    foreach (['exact' => $entries['exact'], 'prefix' => $entries['prefix']] as $kind => $group) {
        foreach ($group as $route => $target) {
            [$slug, $section] = array_pad(explode('#', $target, 2), 2, null);
            $slugs = userGuideSectionSlugs($slug);

            if ($slugs === null) {
                $problems[] = "[{$kind}] {$route} -> {$target}: berkas docs/user-guide-{$slug}.md tidak ada";

                continue;
            }

            if ($section !== null && ! in_array($section, $slugs, true)) {
                $problems[] = "[{$kind}] {$route} -> {$target}: anchor tidak cocok dengan heading level-2";
            }
        }
    }

    expect($problems)->toBe([]);
});

test('every ROUTE_HELP_SLUGS key is a real route in app-routes.tsx', function () {
    $entries = pageHelpMapEntries();
    $registered = array_flip(userGuideRoutePaths());

    expect($registered)->not->toBeEmpty();

    $missing = [];

    foreach (array_keys($entries['exact']) as $route) {
        if (! isset($registered[$route])) {
            $missing[] = $route;
        }
    }

    expect($missing)->toBe([]);
});

test('every MenuSeeder leaf url resolves through page-help-map to an existing user guide', function () {
    $entries = pageHelpMapEntries();
    $urls = extractUserGuideMenuUrls(userGuideMenuSeederSource());

    expect($urls)->not->toBeEmpty();

    $excluded = ['settings', 'user-guide'];
    $problems = [];

    foreach ($urls as $url) {
        $path = '/' . trim($url, '/');
        $target = $entries['exact'][$path] ?? null;

        if ($target === null) {
            foreach ($entries['prefix'] as $prefix => $prefixTarget) {
                if ($path === $prefix || str_starts_with($path, "{$prefix}/")) {
                    $target = $prefixTarget;
                    break;
                }
            }
        }

        if ($target === null) {
            $first = explode('/', trim($path, '/'))[0];
            $target = in_array($first, $excluded, true) ? null : $first;
        }

        if ($target === null) {
            continue;
        }

        $slug = explode('#', $target, 2)[0];

        if (userGuideSectionSlugs($slug) === null) {
            $problems[] = "{$path} -> {$target}: berkas docs/user-guide-{$slug}.md tidak ada";
        }
    }

    expect($problems)->toBe([]);
});

test('previously unmapped SPA routes are explicitly mapped in page-help-map', function () {
    $exact = pageHelpMapEntries()['exact'];

    $expected = [
        '/assistant' => 'ai-assistant',
        '/coretax-exports' => 'tax-coretax',
        '/tax-invoices' => 'tax-coretax',
        '/tax-rules' => 'tax-coretax',
        '/withholding-tax-slips' => 'tax-coretax',
        '/reports/tax-reconciliation' => 'tax-coretax',
        '/sales-orders' => 'sales-o2c',
        '/sales-quotations' => 'sales-o2c',
        '/sales-returns' => 'sales-o2c',
        '/delivery-orders' => 'sales-o2c',
        '/product-prices' => 'sales-o2c',
        '/crm-leads' => 'crm',
        '/crm-opportunities' => 'crm',
        '/hr/attendance' => 'hrm-payroll',
        '/hr/leaves' => 'hrm-payroll',
        '/hr/overtime' => 'hrm-payroll',
        '/hr/payroll-runs' => 'hrm-payroll',
        '/hr/payroll-settings' => 'hrm-payroll',
        '/exchange-rates' => 'multi-currency',
        '/fx-revaluations' => 'multi-currency',
        '/expense-categories' => 'treasury-expense',
        '/petty-cash' => 'treasury-expense',
        '/landed-costs' => 'wms-advanced',
        '/product-lots' => 'wms-advanced',
        '/product-serials' => 'wms-advanced',
        '/reorder-points' => 'wms-advanced',
        '/document-sequences' => 'sales-o2c',
        '/reports/profit-loss-by-department' => 'financial-reports',
    ];

    foreach ($expected as $route => $slug) {
        expect($exact)->toHaveKey($route);
        expect(explode('#', $exact[$route], 2)[0])->toBe($slug);
    }
});

test('all relative markdown links between user guides resolve to existing files and anchors', function () {
    $broken = [];

    foreach (glob(base_path('docs/user-guide-*.md')) ?: [] as $file) {
        $content = (string) file_get_contents($file);

        preg_match_all('/\]\(([^)\s#]+\.md)(?:#([^)]*))?\)/', $content, $links, PREG_SET_ORDER);

        foreach ($links as $link) {
            $target = $link[1];

            if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $target) === 1) {
                continue;
            }

            $label = basename($file) . ' -> ' . $link[0];
            $resolved = realpath(dirname($file) . '/' . $target);

            if ($resolved === false || ! is_file($resolved)) {
                $broken[] = $label;

                continue;
            }

            $anchor = $link[2] ?? '';

            if ($anchor !== '' && preg_match('/^user-guide-([a-z0-9-]+)\.md$/', basename($resolved), $guide) === 1) {
                $slugs = userGuideSectionSlugs($guide[1]);

                if ($slugs === null || ! in_array($anchor, $slugs, true)) {
                    $broken[] = $label . ' (anchor)';
                }
            }
        }
    }

    expect($broken)->toBe([]);
});

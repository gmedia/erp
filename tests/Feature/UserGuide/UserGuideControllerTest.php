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

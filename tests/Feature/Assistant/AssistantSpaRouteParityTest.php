<?php

use App\Services\Assistant\Knowledge\GuideParser;
use App\Services\Assistant\Knowledge\KnowledgeSearch;
use App\Services\Assistant\Tools\ReportLinkCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

uses()->group('assistant');

/** Pola URL internal aman (sama dengan SearchUserGuideTool::SAFE_URL_PATTERN, §6.2.3). */
const ASSISTANT_SAFE_URL_PATTERN = '/^\/(?!\/)[a-zA-Z0-9_\-\/?=&#]*$/';

/**
 * Ekstrak path rute dari JSX `path="..."` dan objek `ModuleRouteDefinition` (`path: '...'` / `path: "..."`).
 *
 * @return list<string>
 */
function spaRoutePathsFromSource(string $source): array
{
    preg_match_all('/path=["\']([^"\']+)["\']/', $source, $jsx);
    preg_match_all('/\bpath\s*:\s*["\']([^"\']+)["\']/', $source, $object);

    return array_values(array_unique([...$jsx[1], ...$object[1]]));
}

/**
 * Path rute dari app-routes.tsx dan berkas drop-in `route-modules/modules/*.tsx` terurut.
 *
 * @return list<string>
 */
function registeredSpaRoutePaths(): array
{
    $files = [base_path('resources/js/app-routes.tsx')];
    $moduleFiles = array_values(array_filter(
        File::glob(base_path('resources/js/route-modules/modules/*.tsx')) ?: [],
        'is_file',
    ));
    sort($moduleFiles);

    $paths = [];

    foreach ([...$files, ...$moduleFiles] as $file) {
        $paths = [...$paths, ...spaRoutePathsFromSource(File::get($file))];
    }

    return array_values(array_unique($paths));
}

/**
 * Ubah daftar path menjadi regex jangkar. Segmen `:param` menjadi `[^/]+`.
 * Catch-all `*` sengaja dilewati.
 *
 * @param  list<string>  $paths
 * @return list<array{path: string, regex: string}>
 */
function spaRoutePatternsForPaths(array $paths): array
{
    $routes = [];

    foreach ($paths as $path) {
        if ($path === '*') {
            continue;
        }

        $pattern = preg_replace('/:[A-Za-z_][A-Za-z0-9_]*/', '[^/]+', $path);
        $routes[] = [
            'path' => $path,
            'regex' => '/^' . str_replace('/', '\/', (string) $pattern) . '$/',
        ];
    }

    return $routes;
}

/**
 * Ekstrak seluruh rute dari app-routes.tsx dan modul rute drop-in, lalu ubah menjadi regex jangkar.
 *
 * @return list<array{path: string, regex: string}>
 */
function spaRoutePatterns(): array
{
    return spaRoutePatternsForPaths(registeredSpaRoutePaths());
}

/**
 * Pastikan URL (tanpa query/fragment) cocok dengan salah satu rute SPA terdaftar.
 */
function matchesSpaRoute(string $url): bool
{
    $pathOnly = strtok($url, '?#');

    if ($pathOnly === false) {
        return false;
    }

    foreach (spaRoutePatterns() as $route) {
        if (preg_match($route['regex'], $pathOnly) === 1) {
            return true;
        }
    }

    return false;
}

it('mengekstrak rute SPA terdaftar dari app-routes.tsx (termasuk parameter dinamis)', function () {
    $routes = collect(spaRoutePatterns())->pluck('path');

    expect($routes)->toContain('/user-guide', '/assistant', '/stock-monitor', '/reports/trial-balance');
    expect($routes)->toContain('/assets/:id', '/vehicle-loans/:id', '/asset-stocktakes/:id/perform');
    expect($routes)->not->toContain('*');
});

it('mengurai rute ModuleRouteDefinition bergaya objek dari modul rute', function () {
    $source = <<<'TSX'
        export const routes: ModuleRouteDefinition[] = [
            { path: '/cutover-wizard', element: <CutoverWizard /> },
            { path: "/cutover-wizard/:step", element: <Step /> },
        ];
        TSX;

    $paths = spaRoutePathsFromSource($source);

    expect($paths)->toBe(['/cutover-wizard', '/cutover-wizard/:step']);

    $patterns = collect(spaRoutePatternsForPaths($paths))->keyBy('path');

    expect(preg_match($patterns['/cutover-wizard']['regex'], '/cutover-wizard'))->toBe(1)
        ->and(preg_match($patterns['/cutover-wizard/:step']['regex'], '/cutover-wizard/review'))->toBe(1)
        ->and(preg_match($patterns['/cutover-wizard']['regex'], '/other'))->toBe(0);
});

it('setiap slug ReportLinkCatalog memiliki rute SPA yang terdaftar', function () {
    $entries = app(ReportLinkCatalog::class)->entries();

    expect($entries)->not->toBeEmpty();

    foreach ($entries as $slug => $entry) {
        expect(matchesSpaRoute($entry['route']))
            ->toBeTrue("Rute katalog laporan '{$slug}' ({$entry['route']}) tidak ada di app-routes.tsx");
        expect(preg_match(ASSISTANT_SAFE_URL_PATTERN, $entry['route']))
            ->toBe(1, "Rute '{$slug}' tidak lolos pola URL aman §6.2.3");
    }
});

it('setiap tautan panduan KnowledgeSearch cocok dengan rute SPA dan pola URL aman', function () {
    $parser = app(GuideParser::class);
    $search = app(KnowledgeSearch::class);

    Cache::flush();

    $chunks = $parser->parseCorpus();
    expect($chunks)->not->toBeEmpty();

    $checked = 0;

    foreach ($chunks as $chunk) {
        $hits = $search->search($chunk->heading, 10);

        $hit = collect($hits)->first(
            fn ($h) => str_contains($h->url, 'slug=' . rawurlencode($chunk->slug)),
        );

        if ($hit === null) {
            continue;
        }

        $checked++;

        expect(matchesSpaRoute($hit->url))
            ->toBeTrue("Tautan panduan '{$hit->url}' tidak cocok dengan app-routes.tsx");
        expect(preg_match(ASSISTANT_SAFE_URL_PATTERN, $hit->url))
            ->toBe(1, "Tautan panduan '{$hit->url}' tidak lolos pola URL aman §6.2.3");
    }

    expect($checked)->toBeGreaterThan(0);
});

it('setiap slug laporan pada golden set Asisten memiliki rute SPA valid', function () {
    $entries = app(ReportLinkCatalog::class)->entries();
    $files = File::glob(base_path('tests/assistant-golden/*.yaml'));
    expect($files)->not->toBeEmpty();

    $checked = 0;

    foreach ($files as $file) {
        $data = Yaml::parseFile($file);

        foreach ($data['cases'] ?? [] as $case) {
            $report = $case['expected_args']['slug'] ?? null;

            if (! is_string($report)) {
                continue;
            }

            $checked++;

            expect(array_key_exists($report, $entries))
                ->toBeTrue("Slug golden '{$report}' di {$file} tidak ada di ReportLinkCatalog");
            expect(matchesSpaRoute($entries[$report]['route']))
                ->toBeTrue("Slug golden '{$report}' di {$file} memetakan ke rute yang tidak ada di app-routes.tsx");
        }
    }

    expect($checked)->toBeGreaterThan(0);
});

it('setiap URL internal pada korpus tool Asisten valid terhadap app-routes.tsx', function () {
    $toolFiles = File::glob(base_path('app/Services/Assistant/Tools/*.php'));
    $urls = [];

    foreach ($toolFiles as $file) {
        preg_match_all("/'(\/[a-z][a-zA-Z0-9_\-\/]*)'/", File::get($file), $matches);
        $urls = array_merge($urls, $matches[1]);
    }

    foreach (array_unique($urls) as $url) {
        // Hanya path yang menyerupai rute SPA; konstanta internal API (mis. /internal/...) diabaikan.
        if (str_starts_with($url, '/internal') || str_starts_with($url, '/api')) {
            continue;
        }

        expect(matchesSpaRoute($url))
            ->toBeTrue("URL '{$url}' pada tool Asisten tidak cocok dengan app-routes.tsx");
    }
});

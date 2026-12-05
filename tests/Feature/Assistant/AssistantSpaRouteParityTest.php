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
 * Ekstrak seluruh atribut `path="..."` dari app-routes.tsx dan ubah menjadi regex jangkar.
 * Segmen `:param` menjadi `[^/]+`. Catch-all `*` sengaja dilewati.
 *
 * @return list<array{path: string, regex: string}>
 */
function spaRoutePatterns(): array
{
    $source = File::get(base_path('resources/js/app-routes.tsx'));

    preg_match_all('/path="([^"]+)"/', $source, $matches);

    $routes = [];

    foreach ($matches[1] as $path) {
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

    // Kesenjangan yang diketahui (lihat laporan audit #940). Slug di sini tidak ada di
    // ReportLinkCatalog; jangan ditambah diam-diam, buka issue terpisah bila ingin diperbaiki.
    $knownGaps = [
        'stock-on-hand', // tidak ada rute SPA maupun entri katalog
        'purchase-order-status', // rute SPA ada (/reports/purchase-order-status), tetapi belum ada entri katalog
    ];

    $checked = 0;

    foreach ($files as $file) {
        $data = Yaml::parseFile($file);

        foreach ($data['cases'] ?? [] as $case) {
            $report = $case['expected_args']['report'] ?? null;

            if (! is_string($report) || in_array($report, $knownGaps, true)) {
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

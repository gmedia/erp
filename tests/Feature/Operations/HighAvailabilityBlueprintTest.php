<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/*
 * Verifikasi blueprint HA multi-node (T5D-PR1, Issue #1281): dokumen wajib ada,
 * memuat topologi dan diagram Mermaid valid, bebas string merek Rule 0 serta IP
 * publik, semua tautan relatif resolve, dan semua perintah artisan terdaftar.
 */
uses()->group('operations');

const HA_BLUEPRINT_RELATIVE_PATH = 'docs/operations/high-availability-blueprint.md';

function highAvailabilityBlueprint(): string
{
    $path = base_path(HA_BLUEPRINT_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    return File::get($path);
}

test('blueprint memuat bagian topologi HA wajib dan diagram Mermaid valid', function () {
    $doc = highAvailabilityBlueprint();

    $required = [
        'Arsitektur Referensi Multi-Node On-Premise',
        'Reverse Proxy / Load Balancer',
        'TRUSTED_PROXIES',
        'octane:start --server=swoole',
        'Scheduler tepat satu',
        'queue:work',
        'MariaDB 11.x',
        'Valkey',
        'MinIO / S3',
        'Matriks Variabel Lingkungan Wajib Multi-Node',
        'Rolling Deploy',
        'Checklist Verifikasi Kesiapan Produksi HA',
    ];

    foreach ($required as $needle) {
        expect($doc)->toContain($needle);
    }

    expect(preg_match('/```mermaid\n(flowchart (?:LR|TD)\b.*?)```/s', $doc, $matches))->toBe(1);

    $diagram = $matches[1];

    expect(preg_match('/\["[^"]+"\]/', $diagram))->toBe(1)
        ->and(substr_count($doc, '```') % 2)->toBe(0);
});

test('blueprint bebas string merek Rule 0 dan IP server publik', function () {
    $doc = highAvailabilityBlueprint();

    // Dirangkai agar berkas test ini sendiri tidak memicu pemindaian Rule 0.
    foreach (['gm' . 'edia', 'dok' . 'fin', 'dok' . 'pos'] as $forbidden) {
        expect(stripos($doc, $forbidden))->toBeFalse();
    }

    preg_match_all('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', $doc, $matches);

    $publicIps = array_values(array_filter(
        $matches[0],
        static fn (string $ip): bool => filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false,
    ));

    expect($publicIps)->toBe([]);
});

test('semua tautan relatif di blueprint menunjuk berkas yang ada', function () {
    $doc = highAvailabilityBlueprint();

    preg_match_all('/(?<!!)\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $doc, $matches);

    $targets = array_values(array_unique($matches[1]));
    expect($targets)->not->toBeEmpty();

    $base = dirname(base_path(HA_BLUEPRINT_RELATIVE_PATH));
    $missing = [];

    foreach ($targets as $target) {
        if (preg_match('~^(https?:|mailto:|#)~i', $target) === 1) {
            continue;
        }

        $path = rawurldecode((string) parse_url($target, PHP_URL_PATH));

        if ($path === '') {
            continue;
        }

        if (! File::exists($base . DIRECTORY_SEPARATOR . $path)) {
            $missing[] = $target;
        }
    }

    expect($missing)->toBe([]);
});

test('semua perintah artisan di blueprint terdaftar di aplikasi', function () {
    $doc = highAvailabilityBlueprint();

    preg_match_all('/php artisan\s+([a-z][a-z0-9:_-]*)/i', $doc, $matches);

    $commands = array_values(array_unique($matches[1]));
    expect($commands)->not->toBeEmpty();

    $registered = array_keys(Artisan::all());
    $missing = array_values(array_diff($commands, $registered));

    expect($missing)->toBe([]);
});

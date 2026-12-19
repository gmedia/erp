<?php

use App\Services\Operations\PreFlightDoctorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('operations');

/** @return list<string> */
function erpDoctorExpectedCodes(): array
{
    return [
        'app_key',
        'app_debug',
        'app_env',
        'database_connection',
        'pending_migrations',
        'cache_and_valkey',
        'object_storage',
        'storage_permissions',
        'queue_heartbeat',
        'scheduler_heartbeat',
        'backup_freshness',
        'external_endpoints_security',
    ];
}

/**
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: array<string, mixed>, 2: string}
 */
function erpDoctorRun(array $options = []): array
{
    $exitCode = Artisan::call('erp:doctor', $options + ['--json' => true]);
    $output = trim(Artisan::output());
    $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

    return [$exitCode, $report, $output];
}

/**
 * @return array{env: mixed, server: mixed, getenv: string|false}
 */
function erpDoctorRawEnvSnapshot(string $key): array
{
    return [
        'env' => $_ENV[$key] ?? null,
        'server' => $_SERVER[$key] ?? null,
        'getenv' => getenv($key),
    ];
}

/**
 * @param  array{env: mixed, server: mixed, getenv: string|false}  $snapshot
 */
function erpDoctorRestoreRawEnv(string $key, array $snapshot): void
{
    if ($snapshot['env'] === null) {
        unset($_ENV[$key]);
    } else {
        $_ENV[$key] = $snapshot['env'];
    }

    if ($snapshot['server'] === null) {
        unset($_SERVER[$key]);
    } else {
        $_SERVER[$key] = $snapshot['server'];
    }

    if ($snapshot['getenv'] === false) {
        putenv($key);
    } else {
        putenv($key . '=' . $snapshot['getenv']);
    }
}

function erpDoctorSetRawEnv(string $key, string $value): void
{
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
    putenv($key . '=' . $value);
}

/**
 * @param  array<string, mixed>  $report
 * @return array<string, mixed>
 */
function erpDoctorCheck(array $report, string $code): array
{
    $check = collect($report['checks'])->firstWhere('code', $code);

    expect($check)->toBeArray();

    return $check;
}

test('erp:doctor --json emits valid report with all twelve check codes and summary counts', function () {
    [$exitCode, $report, $raw] = erpDoctorRun();

    expect($exitCode)->toBe(0)
        ->and($report['strict'])->toBeFalse()
        ->and($report['status'])->toBeIn(['ok', 'warning', 'failed'])
        ->and($report['summary'])->toHaveKeys(['ok', 'warning', 'failed', 'total'])
        ->and($report['summary']['total'])->toBe(12)
        ->and($report['checks'])->toHaveCount(12)
        ->and(array_column($report['checks'], 'code'))->toBe(erpDoctorExpectedCodes())
        ->and($raw)->not->toBe('');

    foreach ($report['checks'] as $check) {
        expect($check)->toHaveKeys(['code', 'category', 'status', 'message', 'hint'])
            ->and($check['status'])->toBeIn(['ok', 'warning', 'failed'])
            ->and($check['category'])->not->toBe('')
            ->and($check['message'])->toBeString()
            ->and($check['hint'])->toBeString();
    }

    $statuses = array_count_values(array_column($report['checks'], 'status'));

    expect($report['summary']['ok'])->toBe($statuses['ok'] ?? 0)
        ->and($report['summary']['warning'])->toBe($statuses['warning'] ?? 0)
        ->and($report['summary']['failed'])->toBe($statuses['failed'] ?? 0)
        ->and($report['summary']['ok'] + $report['summary']['warning'] + $report['summary']['failed'])->toBe(12);
});

test('app_debug check fails on raw APP_DEBUG=true even when config debug is forced false in production', function () {
    $originalEnvironment = app()->environment();
    $snapshot = erpDoctorRawEnvSnapshot('APP_DEBUG');

    try {
        app()->detectEnvironment(fn () => 'production');
        config(['app.env' => 'production', 'app.debug' => false]);
        erpDoctorSetRawEnv('APP_DEBUG', 'true');

        [$exitCode, $report] = erpDoctorRun();
        $check = erpDoctorCheck($report, 'app_debug');

        expect($check['status'])->toBe('failed')
            ->and($check['message'])->toContain('APP_DEBUG')
            ->and($exitCode)->toBe(1);
    } finally {
        erpDoctorRestoreRawEnv('APP_DEBUG', $snapshot);
        app()->detectEnvironment(fn () => $originalEnvironment);
    }
});

test('app_debug check fails when config debug is enabled in production', function () {
    $originalEnvironment = app()->environment();
    $snapshot = erpDoctorRawEnvSnapshot('APP_DEBUG');

    try {
        app()->detectEnvironment(fn () => 'production');
        config(['app.env' => 'production', 'app.debug' => true]);
        erpDoctorSetRawEnv('APP_DEBUG', 'false');

        [$exitCode, $report] = erpDoctorRun();

        expect(erpDoctorCheck($report, 'app_debug')['status'])->toBe('failed')
            ->and($exitCode)->toBe(1);
    } finally {
        erpDoctorRestoreRawEnv('APP_DEBUG', $snapshot);
        app()->detectEnvironment(fn () => $originalEnvironment);
    }
});

test('strict mode escalates warning-level production issues to non-zero exit code', function () {
    config(['filesystems.disks.backups' => [
        'driver' => 'local',
        'root' => storage_path('framework/testing/backups'),
        'throw' => false,
    ]]);
    Storage::fake('backups');
    $name = (string) config('backup.backup.name');
    Storage::disk('backups')->put("{$name}/" . now()->format('Y-m-d-H-i-s') . '.zip', str_repeat('x', 2048));
    config(['backup.backup.password' => null]);

    [$normalExit, $normalReport] = erpDoctorRun();

    expect(erpDoctorCheck($normalReport, 'app_env')['status'])->toBe('warning')
        ->and(erpDoctorCheck($normalReport, 'backup_freshness')['status'])->toBe('warning')
        ->and($normalExit)->toBe(0);

    [$strictExit, $strictReport] = erpDoctorRun(['--strict' => true]);

    expect($strictReport['strict'])->toBeTrue()
        ->and($strictReport['status'])->toBe('failed')
        ->and(erpDoctorCheck($strictReport, 'app_env')['status'])->toBe('failed')
        ->and(erpDoctorCheck($strictReport, 'backup_freshness')['status'])->toBe('failed')
        ->and($strictExit)->toBe(1);
});

test('doctor output redacts secrets passwords ips urls and absolute paths from config and exceptions', function () {
    $secret = 'FAKE_SECRET_TOKEN_9f8e7d6c';
    $password = 'FAKE_PASSWORD_abc123';
    $ip = '203.0.113.77';
    $url = 'https://collector.example.invalid/v1/traces?token=' . $secret;
    $absolutePath = '/var/www/private-erp/storage/logs';

    config([
        'app.key' => 'FAKE_SECRET_KEY_VALUE',
        'app.url' => 'https://user:' . $password . '@erp.example.invalid/app',
        'backup.backup.password' => $password,
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => 'http://' . $ip . '/v1/traces',
        'assistant.base_url' => $url,
    ]);

    Storage::shouldReceive('disk')->andThrow(
        new RuntimeException("connect {$url} password={$password} ip={$ip} path={$absolutePath} secret={$secret}"),
    );

    [, , $jsonOutput] = erpDoctorRun();

    Artisan::call('erp:doctor');
    $textOutput = Artisan::output();

    foreach ([$jsonOutput, $textOutput] as $output) {
        expect($output)
            ->not->toContain($secret)
            ->not->toContain($password)
            ->not->toContain($ip)
            ->not->toContain('collector.example.invalid')
            ->not->toContain('erp.example.invalid')
            ->not->toContain($absolutePath)
            ->not->toContain('/var/www/private-erp')
            ->not->toContain('https://')
            ->not->toContain('http://');
    }
});

test('external endpoint check fails for OTEL metadata IPs without leaking them', function (string $endpoint, string $needle) {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => $endpoint,
        'opentelemetry.allow_cloud' => false,
    ]);

    [$exitCode, $report, $raw] = erpDoctorRun();
    $check = erpDoctorCheck($report, 'external_endpoints_security');

    expect($check['status'])->toBe('failed')
        ->and($check['message'])->not->toContain($needle)
        ->and($raw)->not->toContain($needle)
        ->and($exitCode)->toBe(1);
})->with([
    'imds v4' => ['http://169.254.169.254/latest/meta-data', '169.254.169.254'],
    'imds v6' => ['http://[fd00:ec2::254]/latest/meta-data', 'fd00:ec2::254'],
]);

test('external endpoint check fails for assistant metadata endpoint without leaking it', function () {
    config([
        'assistant.base_url' => 'http://169.254.169.254/v1',
        'assistant.allow_cloud' => false,
    ]);

    [$exitCode, $report, $raw] = erpDoctorRun();

    expect(erpDoctorCheck($report, 'external_endpoints_security')['status'])->toBe('failed')
        ->and($raw)->not->toContain('169.254.169.254')
        ->and($exitCode)->toBe(1);
});

test('cache_and_valkey check reuses Redis health check', function () {
    $connection = Mockery::mock();
    $connection->shouldReceive('ping')->andReturn('PONG');
    $connection->shouldReceive('command')->with('info', ['memory'])->andReturn(['used_memory' => 1024]);
    Redis::shouldReceive('connection')->with('default')->andReturn($connection);

    $report = app(PreFlightDoctorService::class)->run();

    expect(erpDoctorCheck($report, 'cache_and_valkey')['status'])->toBe('ok');
});

test('cache_and_valkey failure message does not leak redis credentials', function () {
    Redis::shouldReceive('connection')->andThrow(
        new RuntimeException('Connection refused tcp://valkey.internal:6379 auth=FAKE_REDIS_SECRET password=FAKE_REDIS_PASSWORD'),
    );

    $report = app(PreFlightDoctorService::class)->run();
    $check = erpDoctorCheck($report, 'cache_and_valkey');

    expect($check['status'])->toBe('warning')
        ->and($check['message'])->not->toContain('valkey.internal')
        ->and($check['message'])->not->toContain('FAKE_REDIS_SECRET')
        ->and($check['message'])->not->toContain('FAKE_REDIS_PASSWORD');
});

<?php

use App\Actions\SystemHealth\GetSystemHealthMetricsAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('system-health');

beforeEach(function () {
    Mail::fake();
    Cache::flush();
    Storage::fake('backups');
});

test('unauthenticated request is rejected on metrics endpoint', function () {
    $this->getJson('/api/system-health/metrics')->assertUnauthorized();
});

test('user without system_health permission gets 403 on metrics endpoint', function (array $permissions) {
    Sanctum::actingAs(createTestUserWithPermissions($permissions), ['*']);

    $this->getJson('/api/system-health/metrics')->assertForbidden();
})->with([
    'no permission' => [[]],
    'other admin permission' => [['admin_setting']],
]);

test('user with system_health permission reads every metric group', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $response = $this->getJson('/api/system-health/metrics')
        ->assertOk()
        ->assertJsonStructure([
            'generated_at',
            'cache_ttl_seconds',
            'database' => [
                'driver', 'available', 'threads_connected', 'threads_running', 'max_connections',
                'connection_usage_pct', 'buffer_pool_hit_ratio_pct', 'row_lock_waits', 'slow_queries',
                'db_size_mb', 'top_tables' => [['name', 'size_mb']],
            ],
            'queues' => ['connection', 'failed_jobs', 'queues' => [['name', 'pending']]],
            'cache' => [
                'driver', 'backend', 'used_memory_mb', 'maxmemory_mb', 'evicted_keys', 'hit_rate_pct',
            ],
            'php' => [
                'version', 'sapi', 'memory_limit_mb', 'memory_limit_raw', 'current_memory_mb', 'opcache_enabled',
            ],
            'storage' => ['disk_free_gb', 'disk_total_gb', 'disk_used_pct'],
            'backups' => ['available', 'count', 'newest_at', 'age_hours'],
        ]);

    expect($response->json('cache_ttl_seconds'))->toBe(GetSystemHealthMetricsAction::CACHE_TTL_SECONDS)
        ->and($response->json('php.version'))->toBe(PHP_VERSION)
        ->and($response->json('php.opcache_enabled'))->toBeBool()
        ->and($response->json('database.available'))->toBeTrue()
        ->and($response->json('database.threads_connected'))->toBeInt()->toBeGreaterThan(0)
        ->and($response->json('database.max_connections'))->toBeInt()->toBeGreaterThan(0)
        ->and($response->json('database.connection_usage_pct'))->toBeGreaterThan(0)->toBeLessThanOrEqual(100)
        ->and($response->json('database.buffer_pool_hit_ratio_pct'))->toBeNumeric()
        ->and($response->json('database.buffer_pool_hit_ratio_pct'))->toBeGreaterThanOrEqual(0)
        ->and($response->json('database.buffer_pool_hit_ratio_pct'))->toBeLessThanOrEqual(100)
        ->and($response->json('database.db_size_mb'))->toBeGreaterThan(0)
        ->and($response->json('database.top_tables'))->toHaveCount(5)
        ->and($response->json('storage.disk_used_pct'))->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100);
});

test('metrics are cached until the ttl expires', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);
    $this->freezeSecond();

    $first = $this->getJson('/api/system-health/metrics')->assertOk()->json('generated_at');

    expect(Cache::has(GetSystemHealthMetricsAction::CACHE_KEY))->toBeTrue();

    $this->travel(GetSystemHealthMetricsAction::CACHE_TTL_SECONDS - 5)->seconds();

    expect($this->getJson('/api/system-health/metrics')->assertOk()->json('generated_at'))->toBe($first);

    $this->travel(10)->seconds();

    expect($this->getJson('/api/system-health/metrics')->assertOk()->json('generated_at'))->not->toBe($first);
});

test('pending jobs are counted per queue and failed jobs in total', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);
    config(['queue.default' => 'database']);

    foreach (['default', 'default', 'assistant', 'unlisted'] as $queue) {
        DB::table('jobs')->insert([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 0,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ]);
    }

    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'RuntimeException',
    ]);

    $response = $this->getJson('/api/system-health/metrics')->assertOk();

    expect($response->json('queues'))->toBe([
        'connection' => 'database',
        'failed_jobs' => 1,
        'queues' => [
            ['name' => 'default', 'pending' => 2],
            ['name' => 'high', 'pending' => 0],
            ['name' => 'assistant', 'pending' => 1],
        ],
    ]);
});

test('assistant backlog is read from its own connection when the default queue uses another driver', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);
    config(['queue.default' => 'sync', 'queue.connections.assistant.driver' => 'database']);

    DB::table('jobs')->insert([
        'queue' => 'assistant',
        'payload' => '{}',
        'attempts' => 0,
        'available_at' => now()->timestamp,
        'created_at' => now()->timestamp,
    ]);

    $queues = collect($this->getJson('/api/system-health/metrics')->assertOk()->json('queues.queues'));

    expect($queues->pluck('pending', 'name')->all())->toBe(['default' => 0, 'high' => 0, 'assistant' => 1]);
});

test('failing probes return null without failing the endpoint', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    // Store array sudah ter-resolve di beforeEach, jadi hanya probe Redis yang memakai koneksi ini.
    config([
        'cache.stores.array.driver' => 'redis',
        'cache.stores.array.connection' => 'missing',
        'queue.default' => 'missing',
        'filesystems.disks.backups' => null,
    ]);
    Storage::forgetDisk('backups');

    $response = $this->getJson('/api/system-health/metrics')->assertOk();

    expect($response->json('cache'))->toBe([
        'driver' => 'array',
        'backend' => 'redis',
        'used_memory_mb' => null,
        'maxmemory_mb' => null,
        'evicted_keys' => null,
        'hit_rate_pct' => null,
    ])
        ->and($response->json('queues.queues.0'))->toBe(['name' => 'default', 'pending' => null])
        ->and($response->json('backups'))->toBe([
            'available' => false,
            'count' => null,
            'newest_at' => null,
            'age_hours' => null,
        ])
        ->and($response->json('database.available'))->toBeTrue();
});

test('cache memory metrics stay null for a non redis store', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $cache = $this->getJson('/api/system-health/metrics')->assertOk()->json('cache');

    expect($cache)->toMatchArray(['backend' => 'array', 'used_memory_mb' => null, 'hit_rate_pct' => null]);
});

test('memory limit is converted to megabytes', function (string $limit, ?int $expected) {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);
    $original = (string) ini_get('memory_limit');

    try {
        ini_set('memory_limit', $limit);
        $php = $this->getJson('/api/system-health/metrics')->assertOk()->json('php');
    } finally {
        ini_set('memory_limit', $original);
    }

    expect($php['memory_limit_raw'])->toBe($limit)
        ->and($php['memory_limit_mb'])->toBe($expected);
})->with([
    'gigabytes' => ['4G', 4096],
    'lowercase megabytes' => ['4096m', 4096],
    'kilobytes' => ['4194304K', 4096],
    'bytes without suffix' => ['4294967296', 4096],
    'unlimited' => ['-1', null],
]);

test('newest backup age is reported without archive names', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);
    $this->travelTo('2026-12-02 13:30:00');

    $name = config('backup.backup.name');
    Storage::disk('backups')->put("{$name}/2026-12-01-01-30-00.zip", 'zip-content');
    Storage::disk('backups')->put("{$name}/2026-12-02-01-30-00.zip", 'zip-content');

    $response = $this->getJson('/api/system-health/metrics')->assertOk();

    expect($response->json('backups.available'))->toBeTrue()
        ->and($response->json('backups.count'))->toBe(2)
        ->and($response->json('backups.newest_at'))->toStartWith('2026-12-02T01:30:00')
        ->and($response->json('backups.age_hours'))->toEqual(12)
        ->and($response->getContent())->not->toContain('.zip');
});

test('metrics response never leaks filesystem paths or ip addresses', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    // JSON meng-escape garis miring, jadi path harus dicari pada isi yang sudah dinormalkan.
    $content = str_replace('\/', '/', (string) $this->getJson('/api/system-health/metrics')->assertOk()->getContent());

    expect($content)->not->toContain(base_path())
        ->not->toContain(storage_path())
        ->not->toMatch('/([0-9]{1,3}\.){3}[0-9]{1,3}/');
});

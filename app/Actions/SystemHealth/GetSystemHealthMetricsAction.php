<?php

namespace App\Actions\SystemHealth;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Spatie\Backup\BackupDestination\BackupDestination;
use Throwable;

/**
 * Metrik sumber daya untuk halaman Kesehatan Sistem. Hanya angka dan nama teknis yang
 * dikirim ke klien: tanpa host, alamat IP, path berkas, kredensial, atau pesan exception.
 */
class GetSystemHealthMetricsAction
{
    public const CACHE_KEY = 'system-health:metrics:v1';

    public const CACHE_TTL_SECONDS = 20;

    private const BYTES_PER_MB = 1048576;

    private const BYTES_PER_GB = 1073741824;

    private const TOP_TABLES_LIMIT = 5;

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, fn (): array => $this->collect());
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(): array
    {
        return [
            'generated_at' => now()->toIso8601String(),
            'cache_ttl_seconds' => self::CACHE_TTL_SECONDS,
            'database' => $this->database(),
            'queues' => $this->queues(),
            'cache' => $this->cache(),
            'php' => $this->php(),
            'storage' => $this->storage(),
            'backups' => $this->backups(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function database(): array
    {
        $driver = DB::connection()->getDriverName();
        $supported = in_array($driver, ['mysql', 'mariadb'], true);

        $counters = $supported ? $this->attempt(fn (): array => $this->databaseCounters(), []) : [];
        $connected = $counters['threads_connected'] ?? null;
        $maxConnections = $counters['max_connections'] ?? null;

        return [
            'driver' => $driver,
            'available' => $counters !== [],
            'threads_connected' => $connected,
            'threads_running' => $counters['threads_running'] ?? null,
            'max_connections' => $maxConnections,
            'connection_usage_pct' => $this->percentage($connected, $maxConnections),
            'buffer_pool_hit_ratio_pct' => $this->bufferPoolHitRatio($counters),
            'row_lock_waits' => $counters['innodb_row_lock_waits'] ?? null,
            'slow_queries' => $counters['slow_queries'] ?? null,
            'db_size_mb' => $supported ? $this->attempt(fn (): ?float => $this->databaseSizeMb(), null) : null,
            'top_tables' => $supported ? $this->attempt(fn (): array => $this->topTables(), []) : [],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function databaseCounters(): array
    {
        $rows = [
            ...DB::select(
                "SHOW GLOBAL STATUS WHERE Variable_name IN (
                    'Threads_connected', 'Threads_running', 'Innodb_buffer_pool_reads',
                    'Innodb_buffer_pool_read_requests', 'Innodb_row_lock_waits', 'Slow_queries'
                )",
            ),
            ...DB::select("SHOW GLOBAL VARIABLES WHERE Variable_name = 'max_connections'"),
        ];

        $counters = [];

        foreach ($rows as $row) {
            $value = $row->Value ?? null;

            if (is_numeric($value)) {
                $counters[strtolower((string) ($row->Variable_name ?? ''))] = (int) $value;
            }
        }

        return $counters;
    }

    /**
     * @param  array<string, int>  $counters
     */
    private function bufferPoolHitRatio(array $counters): ?float
    {
        $reads = $counters['innodb_buffer_pool_reads'] ?? null;
        $requests = $counters['innodb_buffer_pool_read_requests'] ?? null;

        if ($reads === null || $requests === null) {
            return null;
        }

        return $this->percentage($requests - $reads, $requests);
    }

    private function databaseSizeMb(): ?float
    {
        $row = DB::selectOne(
            'SELECT SUM(data_length + index_length) AS size_bytes
             FROM information_schema.TABLES WHERE table_schema = DATABASE()',
        );

        return $this->convertBytes($this->number($row->size_bytes ?? null), self::BYTES_PER_MB);
    }

    /**
     * @return list<array{name: string, size_mb: float}>
     */
    private function topTables(): array
    {
        $rows = DB::select(
            'SELECT table_name AS name, (data_length + index_length) AS size_bytes
             FROM information_schema.TABLES
             WHERE table_schema = DATABASE() AND data_length IS NOT NULL
             ORDER BY size_bytes DESC, name
             LIMIT ' . self::TOP_TABLES_LIMIT,
        );

        return array_map(fn (object $row): array => [
            'name' => (string) ($row->name ?? ''),
            'size_mb' => $this->convertBytes($this->number($row->size_bytes ?? null), self::BYTES_PER_MB) ?? 0.0,
        ], array_values($rows));
    }

    /**
     * @return array<string, mixed>
     */
    private function queues(): array
    {
        return [
            'connection' => (string) config('queue.default'),
            'failed_jobs' => $this->attempt(
                fn (): ?int => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null,
                null,
            ),
            'queues' => $this->pendingJobs(),
        ];
    }

    /**
     * Antrean asisten berjalan di koneksinya sendiri, yang driver-nya bisa berbeda dari
     * koneksi default (mis. default Redis, asisten database), jadi dihitung per koneksi.
     *
     * @return list<array{name: string, pending: int|null}>
     */
    private function pendingJobs(): array
    {
        $default = (string) config('queue.default');

        $connections = [
            'default' => $default,
            'high' => $default,
            'assistant' => (string) config('assistant.queue_connection', 'assistant'),
        ];

        $databaseQueues = array_keys(array_filter(
            $connections,
            fn (string $connection): bool => config("queue.connections.{$connection}.driver") === 'database',
        ));

        $stored = $databaseQueues === []
            ? []
            : $this->attempt(fn (): array => $this->storedJobCounts($databaseQueues), []);

        $queues = [];

        foreach ($connections as $name => $connection) {
            $queues[] = [
                'name' => $name,
                'pending' => $stored[$name] ?? $this->attempt(
                    fn (): int => Queue::connection($connection)->size($name),
                    null,
                ),
            ];
        }

        return $queues;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, int>
     */
    private function storedJobCounts(array $names): array
    {
        if (! Schema::hasTable('jobs')) {
            return [];
        }

        $totals = DB::table('jobs')
            ->select('queue', DB::raw('COUNT(*) as total'))
            ->whereIn('queue', $names)
            ->groupBy('queue')
            ->pluck('total', 'queue');

        $counts = [];

        foreach ($names as $name) {
            $counts[$name] = (int) ($totals[$name] ?? 0);
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    private function cache(): array
    {
        $store = (string) config('cache.default');
        $backend = (string) config("cache.stores.{$store}.driver");

        $info = in_array($backend, ['redis', 'valkey'], true)
            ? $this->attempt(fn (): array => $this->redisInfo(config("cache.stores.{$store}.connection")), [])
            : [];

        $maxMemory = $this->number($info['maxmemory'] ?? null);
        $evicted = $this->number($info['evicted_keys'] ?? null);
        $hits = $this->number($info['keyspace_hits'] ?? null);
        $misses = $this->number($info['keyspace_misses'] ?? null);

        return [
            'driver' => $store,
            'backend' => $backend,
            'used_memory_mb' => $this->convertBytes($this->number($info['used_memory'] ?? null), self::BYTES_PER_MB),
            'maxmemory_mb' => $maxMemory > 0 ? $this->convertBytes($maxMemory, self::BYTES_PER_MB) : null,
            'evicted_keys' => $evicted === null ? null : (int) $evicted,
            'hit_rate_pct' => $hits === null || $misses === null ? null : $this->percentage($hits, $hits + $misses),
        ];
    }

    /**
     * Phpredis mengembalikan array datar, sedangkan predis mengelompokkannya per seksi.
     *
     * @return array<string, mixed>
     */
    private function redisInfo(?string $connection): array
    {
        $redis = Redis::connection($connection);
        $info = [];

        foreach (['memory', 'stats'] as $section) {
            foreach ((array) $redis->command('info', [$section]) as $key => $value) {
                $info = [...$info, ...(is_array($value) ? $value : [$key => $value])];
            }
        }

        return $info;
    }

    /**
     * @return array<string, mixed>
     */
    private function php(): array
    {
        $memoryLimit = (string) ini_get('memory_limit');

        return [
            'version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'memory_limit_mb' => $this->memoryLimitMb($memoryLimit),
            'memory_limit_raw' => $memoryLimit,
            'current_memory_mb' => round(memory_get_usage(true) / self::BYTES_PER_MB, 2),
            'opcache_enabled' => $this->attempt(fn (): bool => $this->opcacheEnabled(), false),
        ];
    }

    /**
     * Nilai `-1` (tanpa batas) dan format yang tidak dikenal menghasilkan null.
     */
    private function memoryLimitMb(string $limit): ?float
    {
        if (preg_match('/^(\d+)\s*([GMKB]?)$/i', trim($limit), $matches) !== 1) {
            return null;
        }

        $multiplier = match (strtoupper($matches[2])) {
            'G' => self::BYTES_PER_GB,
            'M' => self::BYTES_PER_MB,
            'K' => 1024,
            default => 1,
        };

        return $this->convertBytes((float) $matches[1] * $multiplier, self::BYTES_PER_MB);
    }

    private function opcacheEnabled(): bool
    {
        if (! function_exists('opcache_get_status') || ! filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        $status = opcache_get_status(false);

        return is_array($status) && (bool) $status['opcache_enabled'];
    }

    /**
     * @return array<string, float|null>
     */
    private function storage(): array
    {
        $free = $this->attempt(fn (): ?float => $this->number(disk_free_space(storage_path())), null);
        $total = $this->attempt(fn (): ?float => $this->number(disk_total_space(storage_path())), null);

        return [
            'disk_free_gb' => $this->convertBytes($free, self::BYTES_PER_GB),
            'disk_total_gb' => $this->convertBytes($total, self::BYTES_PER_GB),
            'disk_used_pct' => $free === null || $total === null ? null : $this->percentage($total - $free, $total),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function backups(): array
    {
        $unavailable = ['available' => false, 'count' => null, 'newest_at' => null, 'age_hours' => null];

        return $this->attempt(function () use ($unavailable): array {
            $destination = BackupDestination::create('backups', (string) config('backup.backup.name'));

            // backups() menelan galat koneksi dan mengembalikan koleksi kosong; tanpa cek ini
            // disk yang mati tampil sebagai "0 arsip".
            if (! $destination->isReachable()) {
                return $unavailable;
            }

            $archives = $destination->backups();
            $newest = $archives->newest()?->date();

            return [
                'available' => true,
                'count' => $archives->count(),
                'newest_at' => $newest?->toIso8601String(),
                'age_hours' => $newest === null ? null : round(max(0, $newest->diffInMinutes(now())) / 60, 2),
            ];
        }, $unavailable);
    }

    /**
     * Probe yang gagal hanya mengosongkan nilainya sendiri, bukan seluruh respons.
     *
     * @template TValue
     * @template TFallback
     *
     * @param  Closure(): TValue  $probe
     * @param  TFallback  $fallback
     * @return TValue|TFallback
     */
    private function attempt(Closure $probe, mixed $fallback): mixed
    {
        try {
            return $probe();
        } catch (Throwable $exception) {
            report($exception);

            return $fallback;
        }
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function convertBytes(?float $bytes, int $unit): ?float
    {
        return $bytes === null ? null : round($bytes / $unit, 2);
    }

    private function percentage(int|float|null $part, int|float|null $whole): ?float
    {
        if ($part === null || $whole === null || $whole <= 0) {
            return null;
        }

        return round(min(100, max(0, 100 * $part / $whole)), 2);
    }
}

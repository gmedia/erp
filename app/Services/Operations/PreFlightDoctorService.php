<?php

namespace App\Services\Operations;

use App\Health\Checks\BackupFreshnessHealthCheck;
use App\Health\Checks\DatabaseHealthCheck;
use App\Health\Checks\ObjectStorageCheck;
use App\Health\Checks\PendingMigrationsCheck;
use App\Health\Checks\RedisHealthCheck;
use App\Health\Checks\SchedulerHeartbeatHealthCheck;
use App\Health\SystemHealthSanitizer;
use App\Services\ApOcr\OnPremiseEndpointUrlGuard;
use App\Services\Assistant\Llm\AssistantUrlGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Checks\Result;
use Throwable;

/**
 * Pre-flight production diagnostic (V31-PR3, #1773).
 *
 * Stateless (Octane-safe): every check reads fresh config/runtime state and no
 * result is cached on the instance. All messages and hints are redacted before
 * being returned so secrets, URLs, IPs, and absolute paths never leave the process.
 */
final class PreFlightDoctorService
{
    /**
     * @return array{
     *     status: string,
     *     strict: bool,
     *     summary: array{ok: int, warning: int, failed: int, total: int},
     *     checks: list<array{code: string, category: string, status: string, message: string, hint: string}>
     * }
     */
    public function run(bool $strict = false): array
    {
        $checks = $this->collectChecks();

        if ($strict) {
            foreach ($checks as $index => $check) {
                if ($check['status'] === 'warning') {
                    $checks[$index]['status'] = 'failed';
                }
            }
        }

        $summary = ['ok' => 0, 'warning' => 0, 'failed' => 0, 'total' => count($checks)];

        foreach ($checks as $check) {
            if ($check['status'] === 'ok') {
                $summary['ok']++;
            } elseif ($check['status'] === 'warning') {
                $summary['warning']++;
            } else {
                $summary['failed']++;
            }
        }

        $status = 'ok';

        if ($summary['failed'] > 0) {
            $status = 'failed';
        } elseif ($summary['warning'] > 0) {
            $status = 'warning';
        }

        return [
            'status' => $status,
            'strict' => $strict,
            'summary' => $summary,
            'checks' => $checks,
        ];
    }

    /**
     * @return list<array{code: string, category: string, status: string, message: string, hint: string}>
     */
    private function collectChecks(): array
    {
        return [
            $this->executeCheck('app_key', 'security', fn (): array => $this->inspectAppKey()),
            $this->executeCheck('app_debug', 'security', fn (): array => $this->inspectAppDebug()),
            $this->executeCheck('app_env', 'configuration', fn (): array => $this->inspectAppEnv()),
            $this->executeCheck('database_connection', 'database', fn (): array => $this->inspectDatabaseConnection()),
            $this->executeCheck('pending_migrations', 'database', fn (): array => $this->inspectPendingMigrations()),
            $this->executeCheck('cache_and_valkey', 'cache', fn (): array => $this->inspectCacheAndValkey()),
            $this->executeCheck('object_storage', 'storage', fn (): array => $this->inspectObjectStorage()),
            $this->executeCheck('storage_permissions', 'storage', fn (): array => $this->inspectStoragePermissions()),
            $this->executeCheck('queue_heartbeat', 'operations', fn (): array => $this->inspectQueueHeartbeat()),
            $this->executeCheck('scheduler_heartbeat', 'operations', fn (): array => $this->inspectSchedulerHeartbeat()),
            $this->executeCheck('backup_freshness', 'operations', fn (): array => $this->inspectBackupFreshness()),
            $this->executeCheck('external_endpoints_security', 'security', fn (): array => $this->inspectExternalEndpointsSecurity()),
        ];
    }

    /**
     * @param  callable(): array{status: string, message: string, hint: string}  $callback
     * @return array{code: string, category: string, status: string, message: string, hint: string}
     */
    private function executeCheck(string $code, string $category, callable $callback): array
    {
        try {
            $result = $callback();
        } catch (Throwable $exception) {
            $result = [
                'status' => 'failed',
                'message' => 'Pemeriksaan gagal dijalankan (' . class_basename($exception) . ').',
                'hint' => 'Periksa konfigurasi aplikasi dan log untuk detail lebih lanjut.',
            ];
        }

        return [
            'code' => $code,
            'category' => $category,
            'status' => $result['status'],
            'message' => $this->redact($result['message']),
            'hint' => $this->redact($result['hint']),
        ];
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectAppKey(): array
    {
        $key = config('app.key');

        if (! is_string($key) || trim($key) === '') {
            return $this->checkResult(
                'failed',
                'APP_KEY belum disetel.',
                'Jalankan php artisan key:generate lalu bersihkan cache konfigurasi.',
            );
        }

        $trimmed = trim($key);
        $expectedLength = str_contains(strtoupper($this->configString('app.cipher', 'AES-256-CBC')), '128') ? 16 : 32;

        if (str_starts_with($trimmed, 'base64:')) {
            $decoded = base64_decode(substr($trimmed, 7), true);
            $valid = $decoded !== false && strlen($decoded) === $expectedLength;
        } else {
            $valid = strlen($trimmed) === $expectedLength;
        }

        if (! $valid) {
            return $this->checkResult(
                'failed',
                'APP_KEY tidak memiliki format atau panjang yang valid.',
                'Jalankan php artisan key:generate untuk membuat APP_KEY baru.',
            );
        }

        return $this->checkResult('ok', 'APP_KEY terkonfigurasi dengan format dan panjang yang valid.');
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectAppDebug(): array
    {
        $production = $this->isProduction();
        $configDebug = filter_var(config('app.debug'), FILTER_VALIDATE_BOOLEAN) === true;
        $rawDebug = false;

        foreach ($this->rawEnvValues('APP_DEBUG') as $value) {
            if ($this->isTruthyEnvValue($value)) {
                $rawDebug = true;
            }
        }

        if ($production && ($configDebug || $rawDebug)) {
            $sources = [];

            if ($configDebug) {
                $sources[] = 'config';
            }

            if ($rawDebug) {
                $sources[] = 'environment';
            }

            return $this->checkResult(
                'failed',
                'APP_DEBUG aktif di production (' . implode(' dan ', $sources) . ').',
                'Setel APP_DEBUG=false lalu jalankan php artisan config:clear.',
            );
        }

        if (! $production && ($configDebug || $rawDebug)) {
            return $this->checkResult('ok', 'APP_DEBUG aktif di luar production.');
        }

        return $this->checkResult('ok', 'APP_DEBUG nonaktif untuk production.');
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectAppEnv(): array
    {
        $issues = [];

        if (! $this->isProduction()) {
            $issues[] = 'APP_ENV bukan production';
        }

        $url = $this->configString('app.url');
        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (! is_string($scheme) || strtolower($scheme) !== 'https') {
            $issues[] = 'APP_URL tidak memakai skema https';
        }

        if ($issues !== []) {
            return $this->checkResult(
                'warning',
                'Konfigurasi environment production belum lengkap: ' . implode('; ', $issues) . '.',
                'Setel APP_ENV=production dan APP_URL dengan skema https.',
            );
        }

        return $this->checkResult('ok', 'Environment production dan APP_URL memakai skema https.');
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectDatabaseConnection(): array
    {
        $result = (new DatabaseHealthCheck)->run();
        $baseStatus = $this->mapHealthStatus($result);

        if ($baseStatus === 'failed') {
            return $this->checkResult(
                'failed',
                $this->healthMessage($result, 'Database tidak dapat diakses.'),
                'Periksa layanan database dan konfigurasi koneksi.',
            );
        }

        $driver = DB::getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return $this->checkResult('ok', 'Database dapat diakses (pemeriksaan mode ketat hanya untuk MariaDB/MySQL).');
        }

        $row = DB::selectOne('select version() as version, @@SESSION.sql_mode as sql_mode, @@character_set_database as charset');

        if (! is_object($row)) {
            return $this->checkResult('warning', 'Metadata database tidak dapat dibaca.', 'Periksa izin dan koneksi database.');
        }

        $data = (array) $row;
        $version = $this->safeVersion($data['version'] ?? null);
        $sqlMode = strtoupper((string) ($data['sql_mode'] ?? ''));
        $charset = strtolower(trim((string) ($data['charset'] ?? '')));
        $issues = [];

        if (! str_contains($sqlMode, 'STRICT_TRANS_TABLES') && ! str_contains($sqlMode, 'STRICT_ALL_TABLES')) {
            $issues[] = 'strict SQL mode tidak aktif';
        }

        if ($charset !== 'utf8mb4') {
            $issues[] = 'charset database bukan utf8mb4';
        }

        if ($baseStatus === 'warning') {
            array_unshift($issues, $this->healthMessage($result, 'Koneksi database mendekati batas peringatan'));
        }

        if ($issues !== []) {
            return $this->checkResult(
                'warning',
                'Database dapat diakses (' . $version . '), tetapi ' . implode('; ', $issues) . '.',
                'Aktifkan strict SQL mode dan charset utf8mb4 pada database.',
            );
        }

        return $this->checkResult('ok', 'Database dapat diakses (' . $version . '), strict SQL mode dan utf8mb4 aktif.');
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectPendingMigrations(): array
    {
        $result = (new PendingMigrationsCheck)->run();
        $status = $this->mapHealthStatus($result);
        $pending = (int) ($result->meta['pending'] ?? 0);

        if ($status === 'failed' || $status === 'warning' || $pending > 0) {
            return $this->checkResult(
                'failed',
                $this->healthMessage($result, 'Ada migrasi yang belum dijalankan.'),
                'Jalankan php artisan migrate --force.',
            );
        }

        return $this->checkResult('ok', $this->healthMessage($result, 'Semua migrasi sudah dijalankan.'));
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectCacheAndValkey(): array
    {
        $redisResult = (new RedisHealthCheck)->run();
        $redisStatus = $this->mapHealthStatus($redisResult);
        $cacheStore = $this->configString('cache.default', 'array');
        $cacheDriver = $this->cacheDriver($cacheStore);

        if ($cacheDriver === 'redis') {
            if ($redisStatus === 'failed') {
                return $this->checkResult(
                    'failed',
                    'Cache store Redis dan Valkey/Redis tidak dapat diakses.',
                    'Periksa layanan Valkey/Redis dan konfigurasi koneksi.',
                );
            }

            if ($redisStatus === 'warning') {
                return $this->checkResult('warning', 'Valkey/Redis memerlukan perhatian.', 'Periksa layanan Valkey/Redis.');
            }

            return $this->checkResult('ok', 'Cache store Redis dan Valkey/Redis merespons ping.');
        }

        $key = 'erp:doctor:' . Str::uuid();
        $value = 'probe-' . Str::random(8);

        try {
            $cache = Cache::store($cacheStore);
            $cache->put($key, $value, 30);
            $read = $cache->get($key);
            $cache->forget($key);
        } catch (Throwable $exception) {
            return $this->checkResult(
                'failed',
                'Cache store tidak dapat diakses (' . class_basename($exception) . ').',
                'Periksa konfigurasi dan koneksi cache store.',
            );
        }

        if ($read !== $value) {
            return $this->checkResult('failed', 'Cache store gagal membaca kembali nilai uji.', 'Periksa konfigurasi cache store.');
        }

        if ($redisStatus === 'failed') {
            return $this->checkResult(
                $this->isProduction() ? 'failed' : 'warning',
                'Cache store berfungsi, tetapi Valkey/Redis tidak dapat diakses.',
                'Periksa layanan Valkey/Redis dan konfigurasi koneksi.',
            );
        }

        if ($redisStatus === 'warning') {
            return $this->checkResult('warning', 'Cache store berfungsi, tetapi Valkey/Redis memerlukan perhatian.', 'Periksa layanan Valkey/Redis.');
        }

        return $this->checkResult('ok', 'Cache store berfungsi dan Valkey/Redis merespons ping.');
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectObjectStorage(): array
    {
        $result = (new ObjectStorageCheck)->run();
        $status = $this->mapHealthStatus($result);

        if ($status === 'failed') {
            return $this->checkResult(
                'failed',
                $this->healthMessage($result, 'Penyimpanan objek tidak dapat diakses.'),
                'Periksa konfigurasi object storage dan pastikan bucket dapat ditulis.',
            );
        }

        $warnings = [];

        if ($this->isProduction()) {
            $defaultDisk = $this->configString('filesystems.default', 'local');
            $defaultDriver = $this->configString("filesystems.disks.{$defaultDisk}.driver", $defaultDisk);
            $exportDisk = $this->configString('filesystems.export_disk', 'public');
            $exportDriver = $this->configString("filesystems.disks.{$exportDisk}.driver", $exportDisk);

            if ($defaultDriver !== 's3') {
                $warnings[] = 'disk default bukan object storage';
            }

            if ($exportDriver !== 's3') {
                $warnings[] = 'EXPORT_DISK bukan object storage';
            }
        }

        if ($status === 'warning' || $warnings !== []) {
            $details = $warnings !== [] ? $warnings : ['pemeriksaan melaporkan peringatan'];

            return $this->checkResult(
                'warning',
                'Penyimpanan objek dapat diakses, tetapi ' . implode('; ', $details) . '.',
                'Di production gunakan FILESYSTEM_DISK=s3 dan EXPORT_DISK=s3.',
            );
        }

        return $this->checkResult('ok', $this->healthMessage($result, 'Penyimpanan objek dapat menulis, membaca, dan menghapus berkas.'));
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectStoragePermissions(): array
    {
        $directories = [
            'storage' => storage_path(),
            'bootstrap/cache' => base_path('bootstrap/cache'),
        ];
        $notWritable = [];

        foreach ($directories as $label => $path) {
            if (! is_dir($path) || ! is_writable($path)) {
                $notWritable[] = $label;
            }
        }

        if ($notWritable !== []) {
            return $this->checkResult(
                'failed',
                'Direktori tidak dapat ditulis: ' . implode(', ', $notWritable) . '.',
                'Perbaiki izin tulis direktori storage dan bootstrap/cache.',
            );
        }

        return $this->checkResult('ok', 'Direktori storage dan bootstrap/cache dapat ditulis.');
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectQueueHeartbeat(): array
    {
        return $this->inspectHeartbeat(
            fn (): Result => QueueCheck::new()->onQueue('default')->run(),
            'antrean',
            'Pastikan worker antrean berjalan dan health:queue-check-heartbeat dijadwalkan.',
        );
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectSchedulerHeartbeat(): array
    {
        return $this->inspectHeartbeat(
            fn (): Result => (new SchedulerHeartbeatHealthCheck)->run(),
            'scheduler',
            'Pastikan cron menjalankan schedule:run dan health:schedule-check-heartbeat dijadwalkan.',
        );
    }

    /**
     * @param  callable(): Result  $runner
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectHeartbeat(callable $runner, string $label, string $hint): array
    {
        $status = $this->mapHealthStatus($runner());

        if ($status === 'failed') {
            return $this->checkResult(
                $this->isProduction() ? 'failed' : 'warning',
                "Heartbeat {$label} tidak ditemukan atau kedaluwarsa.",
                $hint,
            );
        }

        if ($status === 'warning') {
            return $this->checkResult('warning', "Heartbeat {$label} terlambat.", $hint);
        }

        return $this->checkResult('ok', "Heartbeat {$label} aktif.");
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectBackupFreshness(): array
    {
        $result = (new BackupFreshnessHealthCheck)->run();
        $status = $this->mapHealthStatus($result);

        if ($status === 'failed') {
            return $this->checkResult(
                $this->isProduction() ? 'failed' : 'warning',
                $this->healthMessage($result, 'Backup terbaru tidak sehat.'),
                'Pastikan backup:run berjalan dan arsip terbaru tersedia.',
            );
        }

        if (! $this->hasBackupPassword()) {
            return $this->checkResult(
                'warning',
                'Backup terbaru sehat, tetapi BACKUP_ARCHIVE_PASSWORD belum disetel.',
                'Setel BACKUP_ARCHIVE_PASSWORD agar arsip backup terenkripsi.',
            );
        }

        if ($status === 'warning') {
            return $this->checkResult('warning', $this->healthMessage($result, 'Backup memerlukan perhatian.'), 'Periksa status backup.');
        }

        return $this->checkResult('ok', $this->healthMessage($result, 'Backup terbaru sehat.'));
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function inspectExternalEndpointsSecurity(): array
    {
        $failures = [];
        $otelEnabled = (bool) config('opentelemetry.enabled', false);
        $otelEndpoint = $this->configString('opentelemetry.endpoint');

        if ($otelEnabled) {
            if ($otelEndpoint === '') {
                $failures[] = 'Endpoint OpenTelemetry kosong saat OTEL_ENABLED aktif';
            } else {
                try {
                    (new OnPremiseEndpointUrlGuard)->validateEndpoint(
                        $otelEndpoint,
                        (bool) config('opentelemetry.allow_cloud', false),
                    );
                } catch (Throwable) {
                    $failures[] = 'Endpoint OpenTelemetry tidak aman atau tidak valid';
                }
            }
        }

        $assistantBaseUrl = $this->configString('assistant.base_url');

        if ($assistantBaseUrl !== '') {
            try {
                (new AssistantUrlGuard)->assertAllowed(
                    $assistantBaseUrl,
                    (bool) config('assistant.allow_cloud', false),
                );
            } catch (Throwable) {
                $failures[] = 'Base URL asisten tidak aman atau tidak valid';
            }
        }

        if ($failures !== []) {
            return $this->checkResult(
                'failed',
                'Validasi endpoint eksternal gagal: ' . implode('; ', $failures) . '.',
                'Gunakan endpoint yang diizinkan dan aktifkan mode cloud hanya bila disetujui.',
            );
        }

        if ($otelEnabled || $assistantBaseUrl !== '') {
            return $this->checkResult('ok', 'Endpoint eksternal lolos validasi keamanan.');
        }

        return $this->checkResult('ok', 'Tidak ada endpoint eksternal aktif untuk divalidasi.');
    }

    /**
     * @return array{status: string, message: string, hint: string}
     */
    private function checkResult(string $status, string $message, string $hint = ''): array
    {
        return ['status' => $status, 'message' => $message, 'hint' => $hint];
    }

    private function isProduction(): bool
    {
        return app()->environment('production') || $this->configString('app.env') === 'production';
    }

    /**
     * @return list<string>
     */
    private function rawEnvValues(string $key): array
    {
        $values = [];
        $candidates = [
            $_ENV[$key] ?? null,
            $_SERVER[$key] ?? null,
            getenv($key),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate)) {
                $values[] = $candidate;
            } elseif (is_int($candidate) || is_bool($candidate)) {
                $values[] = $candidate ? '1' : '0';
            }
        }

        return $values;
    }

    private function isTruthyEnvValue(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function configString(string $key, string $default = ''): string
    {
        $value = config($key, $default);

        return is_string($value) ? $value : $default;
    }

    private function cacheDriver(string $store): string
    {
        return $this->configString("cache.stores.{$store}.driver", $store);
    }

    private function hasBackupPassword(): bool
    {
        $password = config('backup.backup.password');

        return is_string($password) && trim($password) !== '';
    }

    private function mapHealthStatus(Result $result): string
    {
        return match ((string) $result->status) {
            'ok' => 'ok',
            'warning', 'skipped' => 'warning',
            default => 'failed',
        };
    }

    private function healthMessage(Result $result, string $fallback): string
    {
        $message = $result->getNotificationMessage();

        return $message !== '' ? $message : $fallback;
    }

    private function safeVersion(mixed $value): string
    {
        if (! is_string($value)) {
            return 'versi tidak dikenal';
        }

        $trimmed = trim($value);

        if (strlen($trimmed) <= 100 && preg_match('/^([0-9]+(?:\.[0-9]+){1,2})(?=$|[-+])/', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        return 'versi tidak dikenal';
    }

    private function redact(string $value): string
    {
        $clean = SystemHealthSanitizer::message($value);
        $clean = preg_replace('/\b(?:[0-9a-f]{1,4}:){2,7}[0-9a-f]{0,4}\b/i', '[alamat disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('~(?<![\w:/])/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+~', '[path disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('/\b[A-Za-z]:\\\\[^\s]+/', '[path disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('/\b(?:sk|pk|ghp|gho|ghu|ghs|github_pat|glpat|xox[baprs])[-_][A-Za-z0-9_-]{8,}\b/', '[kredensial disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('/\bAKIA[0-9A-Z]{16}\b/', '[kredensial disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('/\bbase64:[A-Za-z0-9+\/=]{8,}\b/', '[kredensial disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('/\b(?:access[_-]?key|private[_-]?key|authorization|credential|bearer)\s*[=:]\s*\S+/i', '[kredensial disembunyikan]', $clean) ?? $clean;

        return $clean;
    }
}

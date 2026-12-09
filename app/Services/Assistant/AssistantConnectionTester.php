<?php

namespace App\Services\Assistant;

use App\Models\Setting;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Llm\LlmClientException;
use App\Services\Assistant\Llm\LlmConnectionCheckResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Uji koneksi Asisten bersama untuk endpoint `test-assistant` dan health check
 * `assistant_provider`. Memakai satu tool dummy `ping` lewat LlmClient; tidak pernah
 * memanggil GET /models dan tidak pernah mengembalikan api_key atau header Authorization.
 */
class AssistantConnectionTester
{
    public const CACHE_TTL_SECONDS = 600;

    public const CACHE_KEY_PREFIX = 'assistant.provider_probe.';

    public const CHAT_TEST_SYSTEM_PROMPT = 'Anda adalah asisten uji konfigurasi ERP. Jawab singkat dan jelas dalam bahasa yang sama dengan pengguna.';

    public const CHAT_TEST_MAX_TOKENS = 256;

    public const CHAT_TEST_TEMPERATURE = 0.2;

    public function __construct(private readonly LlmClient $client) {}

    /**
     * Kunci cache memuat fingerprint konfigurasi (base_url, model, api_key di-hash),
     * sehingga perubahan konfigurasi otomatis membuat entri baru. Hash tidak membocorkan kunci.
     *
     * @param  array{base_url: string, model: string, api_key: string}  $connection
     */
    public static function cacheKey(array $connection): string
    {
        return self::CACHE_KEY_PREFIX . hash('sha256', implode("\n", [
            $connection['base_url'],
            $connection['model'],
            hash('sha256', $connection['api_key']),
        ]));
    }

    /**
     * @param  array<string, mixed>  $overrides  base_url, model, api_key (opsional; kosong = pakai tersimpan/.env)
     */
    public function test(array $overrides = []): AssistantConnectionTestResult
    {
        $connection = $this->resolveConnection($overrides);

        $result = $this->runProbe($connection);

        if ($result->ok) {
            $this->syncSupportsTools($result->supportsTools);
        }

        // Bersihkan probe untuk koneksi uji DAN koneksi tersimpan agar health check tidak basi.
        Cache::forget(self::cacheKey($connection));
        Cache::forget(self::cacheKey($this->resolveConnection([])));

        return $result;
    }

    /**
     * Dipakai health check: hasil di-cache 10 menit per konfigurasi koneksi.
     */
    public function probeCached(): AssistantConnectionTestResult
    {
        $connection = $this->resolveConnection([]);

        return Cache::remember(
            self::cacheKey($connection),
            self::CACHE_TTL_SECONDS,
            fn (): AssistantConnectionTestResult => $this->runProbe($connection),
        );
    }

    /**
     * Uji coba chat: satu prompt singkat tanpa tools dan tanpa menyimpan percakapan.
     * Override form menang; kosong jatuh ke setting tersimpan lalu .env (lihat resolveConnection).
     *
     * @param  array<string, mixed>  $overrides  base_url, model, api_key (opsional)
     */
    public function testChat(string $prompt, array $overrides = []): AssistantChatTestResult
    {
        $connection = $this->resolveConnection($overrides);
        $apiKey = $connection['api_key'];
        $startedAt = microtime(true);

        try {
            $result = $this->client->chat(
                [
                    ['role' => 'system', 'content' => self::CHAT_TEST_SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => $prompt],
                ],
                [],
                [
                    'runtime_overrides' => [
                        'base_url' => $connection['base_url'],
                        'model' => $connection['model'],
                        'api_key' => $apiKey,
                    ],
                    'max_tokens' => self::CHAT_TEST_MAX_TOKENS,
                    'temperature' => self::CHAT_TEST_TEMPERATURE,
                ],
            );

            return AssistantChatTestResult::fromResult($result, $apiKey);
        } catch (LlmClientException $exception) {
            // Hanya kode stabil yang keluar; pesan exception bisa memuat rahasia.
            return AssistantChatTestResult::failed(
                AssistantChatTestResult::knownErrorCode($exception),
                (int) round((microtime(true) - $startedAt) * 1000),
                $connection['model'],
                $apiKey,
            );
        } catch (Throwable $exception) {
            Log::warning('assistant.chat_test_exception', ['exception' => class_basename($exception)]);

            return AssistantChatTestResult::failed(
                LlmClientException::CONNECTION_ERROR,
                (int) round((microtime(true) - $startedAt) * 1000),
                $connection['model'],
                $apiKey,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{base_url: string, model: string, api_key: string}
     */
    public function resolveConnection(array $overrides): array
    {
        $config = new AssistantRuntimeConfig;

        $baseUrl = $this->stringOverride($overrides, 'base_url') ?? $config->baseUrl();
        $explicitKey = $this->stringOverride($overrides, 'api_key');

        // Anti-eksfiltrasi (#1180): api_key tersimpan hanya boleh dikirim ke base_url tersimpan. Bila
        // base_url di-override ke endpoint lain (scheme/host/port/path berbeda), hanya api_key eksplisit
        // dari request yang dipakai; tidak pernah jatuh ke kunci tersimpan.
        $storedKey = $this->sameEndpoint($baseUrl, $config->baseUrl()) ? (string) $config->apiKey() : '';

        return [
            'base_url' => $baseUrl,
            'model' => $this->stringOverride($overrides, 'model') ?? $config->model(),
            'api_key' => $explicitKey ?? $storedKey,
        ];
    }

    private function sameEndpoint(string $candidate, string $stored): bool
    {
        // Parser URL berbeda (PHP vs cURL) menafsirkan userinfo/backslash/query/fragment secara berbeda;
        // URL ambigu tidak pernah dianggap endpoint yang sama dengan yang tersimpan (CWE-200).
        if ($this->isAmbiguousUrl($candidate) || $this->isAmbiguousUrl($stored)) {
            return false;
        }

        return $this->normalizeEndpoint($candidate) === $this->normalizeEndpoint($stored);
    }

    private function isAmbiguousUrl(string $url): bool
    {
        $url = trim($url);

        if (str_contains($url, '\\')) {
            return true;
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return true;
        }

        foreach (['user', 'pass', 'query', 'fragment'] as $key) {
            if (isset($parts[$key])) {
                return true;
            }
        }

        // Penanda `?`/`#`/`@` kosong tidak muncul di parse_url; tolak tetap.
        return preg_match('/[?#@]/', $url) === 1;
    }

    private function normalizeEndpoint(string $url): string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return 'invalid:' . trim($url);
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return implode('|', [
            $scheme,
            strtolower(trim($parts['host'], '[]')),
            $port,
            rtrim($parts['path'] ?? '', '/'),
        ]);
    }

    /**
     * Override koneksi dikirim langsung lewat $options ke LlmClient; config() global
     * tidak pernah dimutasi sehingga aman untuk Octane (worker berumur panjang).
     *
     * @param  array{base_url: string, model: string, api_key: string}  $connection
     */
    private function runProbe(array $connection): AssistantConnectionTestResult
    {
        try {
            $check = $this->client->testToolCall([
                'runtime_overrides' => [
                    'base_url' => $connection['base_url'],
                    'model' => $connection['model'],
                    'api_key' => $connection['api_key'],
                ],
            ]);
        } catch (Throwable $exception) {
            // Pesan exception mentah bisa memuat kunci: hanya nama kelasnya yang dicatat.
            Log::warning('assistant.connection_test_exception', ['exception' => class_basename($exception)]);

            $check = new LlmConnectionCheckResult(
                ok: false,
                supportsTools: false,
                errorCode: LlmClientException::CONNECTION_ERROR,
                latencyMs: 0,
                model: null,
            );
        }

        return AssistantConnectionTestResult::fromCheck($check, $connection['api_key']);
    }

    /**
     * Perbarui flag `assistant_supports_tools` hanya bila berbeda dari nilai tersimpan.
     */
    private function syncSupportsTools(bool $supportsTools): void
    {
        if ((bool) Setting::get('assistant_supports_tools', false) === $supportsTools) {
            return;
        }

        Setting::set('assistant_supports_tools', $supportsTools);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function stringOverride(array $overrides, string $key): ?string
    {
        $value = $overrides[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}

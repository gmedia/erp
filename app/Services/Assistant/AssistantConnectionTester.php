<?php

namespace App\Services\Assistant;

use App\Assistant\AssistantSettings;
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
     * @param  array<string, mixed>  $overrides
     * @return array{base_url: string, model: string, api_key: string}
     */
    public function resolveConnection(array $overrides): array
    {
        $baseUrl = $this->stringOverride($overrides, 'base_url')
            ?? (string) (Setting::get('assistant_base_url') ?? '');
        $model = $this->stringOverride($overrides, 'model')
            ?? (string) (Setting::get('assistant_model') ?? '');
        $apiKey = $this->stringOverride($overrides, 'api_key')
            ?? (string) (Setting::get(AssistantSettings::API_KEY) ?? '');

        return [
            'base_url' => $baseUrl !== '' ? $baseUrl : (string) config('assistant.base_url', ''),
            'model' => $model !== '' ? $model : (string) config('assistant.model', ''),
            'api_key' => $apiKey !== '' ? $apiKey : (string) config('assistant.api_key', ''),
        ];
    }

    /**
     * @param  array{base_url: string, model: string, api_key: string}  $connection
     */
    private function runProbe(array $connection): AssistantConnectionTestResult
    {
        $previous = [
            'assistant.base_url' => config('assistant.base_url'),
            'assistant.model' => config('assistant.model'),
            'assistant.api_key' => config('assistant.api_key'),
        ];

        // Konfigurasi sementara hanya untuk satu panggilan; tidak ditulis ke config/DB.
        config([
            'assistant.base_url' => $connection['base_url'],
            'assistant.model' => $connection['model'],
            'assistant.api_key' => $connection['api_key'],
        ]);

        try {
            $check = $this->client->testToolCall();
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
        } finally {
            config($previous);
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

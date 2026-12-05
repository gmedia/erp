<?php

namespace App\Services\Assistant;

use App\Assistant\AssistantSettings;
use App\Models\Setting;

/**
 * Konfigurasi runtime Asisten AI. Nilai non-rahasia dibaca dari Setting DB grup
 * `assistant` dan jatuh ke `config('assistant.*')` bila kosong/null. Nilai yang
 * tidak punya kunci DB (provider, antrean, batas langkah tool) dibaca dari config.
 *
 * Hasil baca DB di-memo per instance (satu giliran) agar tidak query berulang.
 * `api_key` TIDAK pernah di-memo: hanya dibaca saat diminta.
 *
 * O5: `allowCloud()` hanya dari config/.env; tidak pernah dari DB.
 */
final class AssistantRuntimeConfig
{
    private const REDACTED = '[REDACTED]';

    /**
     * @var array<string, mixed>
     */
    private array $cache = [];

    public function isEnabled(): bool
    {
        return (bool) $this->setting('assistant_enabled', false);
    }

    /**
     * Mode valid: off, guide_only, llm. Nilai lain diperlakukan sebagai off.
     */
    public function mode(): string
    {
        $mode = (string) $this->setting('assistant_mode', AssistantSettings::MODE_OFF);

        return in_array($mode, [
            AssistantSettings::MODE_OFF,
            AssistantSettings::MODE_GUIDE_ONLY,
            AssistantSettings::MODE_LLM,
        ], true) ? $mode : AssistantSettings::MODE_OFF;
    }

    public function isLlmActive(): bool
    {
        return $this->isEnabled() && $this->mode() === AssistantSettings::MODE_LLM;
    }

    public function provider(): string
    {
        return (string) config('assistant.driver', 'openai_compatible');
    }

    public function baseUrl(): string
    {
        return rtrim($this->stringWithFallback('assistant_base_url', 'assistant.base_url'), '/');
    }

    public function model(): string
    {
        return $this->stringWithFallback('assistant_model', 'assistant.model');
    }

    public function apiKey(): ?string
    {
        // Sengaja tidak masuk $cache agar tidak ikut tersimpan di properti objek.
        $key = Setting::get(AssistantSettings::API_KEY);

        if (is_string($key) && $key !== '') {
            return $key;
        }

        $fallback = config('assistant.api_key');

        return is_string($fallback) && $fallback !== '' ? $fallback : null;
    }

    /**
     * O5: tidak pernah dapat diaktifkan dari DB. Selalu mengikuti config/.env.
     */
    public function allowCloud(): bool
    {
        return (bool) config('assistant.allow_cloud', false);
    }

    public function supportsTools(): bool
    {
        return (bool) $this->setting('assistant_supports_tools', false);
    }

    public function maxContextUnits(): int
    {
        return (int) $this->setting('assistant_max_context_units', 16000);
    }

    public function maxOutputUnits(): int
    {
        return (int) $this->setting('assistant_max_output_units', 2048);
    }

    public function dailyBudgetUnits(): int
    {
        return (int) $this->setting('assistant_daily_budget_units', 100000);
    }

    public function pseudonymizePeople(): bool
    {
        return (bool) $this->setting('assistant_pseudonymize_people', false);
    }

    public function pricePerMillionInput(): ?float
    {
        return $this->priceOrNull('assistant_price_input_per_million');
    }

    public function pricePerMillionOutput(): ?float
    {
        return $this->priceOrNull('assistant_price_output_per_million');
    }

    public function timeoutConnect(): int
    {
        $value = $this->setting('assistant_timeout_connect');

        return $value !== null ? (int) $value : (int) config('assistant.timeout_connect', 5);
    }

    public function timeoutTotal(): int
    {
        $value = $this->setting('assistant_timeout_total');

        return $value !== null ? (int) $value : (int) config('assistant.timeout_total', 90);
    }

    public function maxToolSteps(): int
    {
        return (int) config('assistant.max_tool_steps', 4);
    }

    public function queueConnection(): string
    {
        return (string) config('assistant.queue_connection', 'assistant');
    }

    public function queueName(): string
    {
        return (string) config('assistant.queue', 'assistant');
    }

    /**
     * Override siap pakai untuk klien LLM tanpa menyentuh global config.
     * Mengandung api_key mentah: hanya untuk dikirim ke klien HTTP, jangan di-log.
     *
     * @return array{base_url: string, model: string, api_key: ?string, timeout_connect: int, timeout_total: int, supports_tools: bool, allow_cloud: bool}
     */
    public function toLlmRuntimeOverrides(): array
    {
        return [
            'base_url' => $this->baseUrl(),
            'model' => $this->model(),
            'api_key' => $this->apiKey(),
            'timeout_connect' => $this->timeoutConnect(),
            'timeout_total' => $this->timeoutTotal(),
            'supports_tools' => $this->supportsTools(),
            'allow_cloud' => $this->allowCloud(),
        ];
    }

    private function setting(string $key, mixed $default = null): mixed
    {
        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = Setting::get($key, $default);
        }

        return $this->cache[$key] ?? $default;
    }

    private function stringWithFallback(string $settingKey, string $configKey): string
    {
        $value = $this->setting($settingKey);

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return (string) config($configKey, '');
    }

    private function priceOrNull(string $settingKey): ?float
    {
        $value = $this->setting($settingKey);

        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $text = trim((string) $value);

        return is_numeric($text) && (float) $text >= 0 ? (float) $text : null;
    }

    /**
     * Dipakai var_dump/print_r. `api_key` ditutupi; nilai lain aman ditampilkan.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'enabled' => $this->isEnabled(),
            'mode' => $this->mode(),
            'provider' => $this->provider(),
            'base_url' => $this->baseUrl(),
            'model' => $this->model(),
            'api_key' => $this->apiKey() !== null ? self::REDACTED : null,
            'allow_cloud' => $this->allowCloud(),
            'supports_tools' => $this->supportsTools(),
            'pseudonymize_people' => $this->pseudonymizePeople(),
            'timeout_connect' => $this->timeoutConnect(),
            'timeout_total' => $this->timeoutTotal(),
            'max_tool_steps' => $this->maxToolSteps(),
        ];
    }
}

<?php

namespace App\Assistant;

/**
 * Definisi grup Setting "assistant" (Asisten AI). Sumber tunggal untuk migrasi
 * idempoten dan validasi Pengaturan Admin.
 *
 * Nama kunci non-rahasia sengaja tidak memuat kata password/secret/token/key agar
 * tidak tersaring audit. Hanya `assistant_api_key` (tipe encrypted) yang disaring.
 * Tidak ada brand, penyedia LLM, atau nama model default yang di-hardcode.
 */
final class AssistantSettings
{
    public const GROUP = 'assistant';

    public const API_KEY = 'assistant_api_key';

    public const API_KEY_CLEAR = 'assistant_api_key_clear';

    public const MODE_OFF = 'off';

    public const MODE_GUIDE_ONLY = 'guide_only';

    public const MODE_LLM = 'llm';

    /**
     * @return array<string, array{type: string, default: mixed}>
     */
    public static function definitions(): array
    {
        return [
            'assistant_enabled' => ['type' => 'boolean', 'default' => false],
            'assistant_mode' => ['type' => 'string', 'default' => self::MODE_OFF],
            'assistant_base_url' => ['type' => 'string', 'default' => ''],
            'assistant_model' => ['type' => 'string', 'default' => ''],
            self::API_KEY => ['type' => 'encrypted', 'default' => null],
            'assistant_supports_tools' => ['type' => 'boolean', 'default' => false],
            'assistant_supports_stream_usage' => ['type' => 'boolean', 'default' => false],
            'assistant_max_context_units' => ['type' => 'integer', 'default' => 16000],
            'assistant_max_output_units' => ['type' => 'integer', 'default' => 2048],
            'assistant_daily_budget_units' => ['type' => 'integer', 'default' => 100000],
            'assistant_timeout_connect' => ['type' => 'integer', 'default' => 5],
            'assistant_timeout_total' => ['type' => 'integer', 'default' => 90],
            'assistant_pseudonymize_people' => ['type' => 'boolean', 'default' => false],
            'assistant_price_input_per_million' => ['type' => 'string', 'default' => ''],
            'assistant_price_output_per_million' => ['type' => 'string', 'default' => ''],
        ];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::definitions());
    }
}

<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Llm\LlmConnectionCheckResult;

/**
 * Hasil uji koneksi yang aman untuk dikirim ke klien atau health check.
 * Tidak memuat api_key, header Authorization, atau body mentah dari penyedia.
 */
readonly class AssistantConnectionTestResult
{
    public function __construct(
        public bool $ok,
        public bool $supportsTools,
        public ?string $errorCode,
        public int $latencyMs,
        public ?string $model,
    ) {}

    public static function fromCheck(LlmConnectionCheckResult $check, string $apiKey): self
    {
        return new self(
            ok: $check->ok,
            supportsTools: $check->ok && $check->supportsTools,
            errorCode: $check->errorCode === null ? null : self::sanitizeCode($check->errorCode, $apiKey),
            latencyMs: max(0, $check->latencyMs),
            model: $check->model === null ? null : self::sanitizeText($check->model, $apiKey),
        );
    }

    private static function sanitizeCode(string $code, string $apiKey): string
    {
        return self::sanitizeText($code, $apiKey);
    }

    /**
     * Hapus api_key bila (karena alasan apa pun) muncul di teks, dan batasi panjang.
     */
    private static function sanitizeText(string $text, string $apiKey): string
    {
        if ($apiKey !== '') {
            $text = str_replace($apiKey, '[kredensial disembunyikan]', $text);
        }

        return mb_substr($text, 0, 120);
    }

    /**
     * @return array{ok: bool, status: string, supports_tools: bool, latency_ms: int, error_code: string|null, model: string|null}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'status' => $this->ok ? ($this->supportsTools ? 'ok' : 'no_tool_support') : 'failed',
            'supports_tools' => $this->supportsTools,
            'latency_ms' => $this->latencyMs,
            'error_code' => $this->errorCode,
            'model' => $this->model,
        ];
    }
}

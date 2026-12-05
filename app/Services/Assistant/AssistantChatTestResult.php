<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Llm\LlmClientException;
use App\Services\Assistant\Llm\LlmResult;

/**
 * Hasil uji coba chat yang aman untuk dikirim ke klien. Tidak memuat api_key, header
 * Authorization, maupun body mentah dari penyedia; balasan model dibersihkan dari kunci.
 */
readonly class AssistantChatTestResult
{
    public const REPLY_MAX_CHARS = 2000;

    public function __construct(
        public bool $ok,
        public ?string $reply,
        public ?string $model,
        public int $latencyMs,
        public ?string $finishReason,
        public ?int $inputTokens,
        public ?int $outputTokens,
        public ?string $errorCode,
    ) {}

    public static function fromResult(LlmResult $result, string $apiKey): self
    {
        return new self(
            ok: true,
            reply: self::sanitizeReply($result->content ?? '', $apiKey),
            model: self::sanitizeText($result->model, $apiKey),
            latencyMs: max(0, $result->latencyMs),
            finishReason: self::sanitizeText($result->finishReason, $apiKey),
            inputTokens: max(0, $result->usage->tokensIn),
            outputTokens: max(0, $result->usage->tokensOut),
            errorCode: null,
        );
    }

    public static function failed(string $errorCode, int $latencyMs, ?string $model, string $apiKey): self
    {
        return new self(
            ok: false,
            reply: null,
            model: $model === null ? null : self::sanitizeText($model, $apiKey),
            latencyMs: max(0, $latencyMs),
            finishReason: null,
            inputTokens: null,
            outputTokens: null,
            errorCode: self::sanitizeText($errorCode, $apiKey),
        );
    }

    /**
     * Kode error dibatasi ke daftar stabil; selain itu dipetakan ke connection_error.
     */
    public static function knownErrorCode(LlmClientException $exception): string
    {
        return match ($exception->errorCode) {
            LlmClientException::CLOUD_DISABLED,
            LlmClientException::INVALID_URL,
            LlmClientException::HTTP_ERROR,
            LlmClientException::CONNECTION_ERROR,
            LlmClientException::INVALID_RESPONSE => $exception->errorCode,
            default => LlmClientException::CONNECTION_ERROR,
        };
    }

    /**
     * Balasan model boleh panjang (dibatasi REPLY_MAX_CHARS), berbeda dengan metadata.
     */
    private static function sanitizeReply(string $reply, string $apiKey): string
    {
        return mb_substr(self::redactKey($reply, $apiKey), 0, self::REPLY_MAX_CHARS);
    }

    /**
     * Hapus api_key bila (karena alasan apa pun) muncul di teks, dan batasi panjang metadata.
     */
    private static function sanitizeText(string $text, string $apiKey): string
    {
        return mb_substr(self::redactKey($text, $apiKey), 0, 120);
    }

    private static function redactKey(string $text, string $apiKey): string
    {
        return $apiKey === '' ? $text : str_replace($apiKey, '[kredensial disembunyikan]', $text);
    }

    /**
     * @return array{ok: bool, reply: string|null, model: string|null, latency_ms: int, finish_reason: string|null, usage: array{input_tokens: int, output_tokens: int}|null, error_code: string|null}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'reply' => $this->reply,
            'model' => $this->model,
            'latency_ms' => $this->latencyMs,
            'finish_reason' => $this->finishReason,
            'usage' => $this->ok
                ? ['input_tokens' => (int) $this->inputTokens, 'output_tokens' => (int) $this->outputTokens]
                : null,
            'error_code' => $this->errorCode,
        ];
    }
}

<?php

namespace App\Services\Assistant\Llm;

use App\Services\Assistant\AssistantRuntimeConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class OpenAiCompatibleClient implements LlmClient
{
    private const CONNECTION_CHECK_PROMPT = 'Panggil tool ping sekarang.';

    private const MAX_ATTEMPTS = 2;

    /**
     * Kunci `$options` yang dipakai sebagai override konfigurasi, bukan bagian body HTTP.
     * Disaring sebelum payload dibangun agar api_key tidak pernah ikut terkirim ke body JSON.
     */
    private const RUNTIME_OPTION_KEYS = ['runtime_overrides', 'base_url', 'model', 'api_key', 'timeout_connect', 'timeout_total', 'allow_cloud'];

    public function __construct(
        private readonly AssistantUrlGuard $urlGuard,
    ) {}

    /**
     * @return array<string, mixed>
     */
    private static function pingTool(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => 'ping',
                'description' => 'Uji koneksi. Panggil tanpa argumen.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
        ];
    }

    public function chat(array $messages, array $tools = [], array $options = []): LlmResult
    {
        $runtime = $this->resolveRuntime($options);

        $this->urlGuard->assertAllowed($runtime['base_url'], $runtime['allow_cloud']);

        $model = $runtime['model'];
        $payload = ['messages' => $messages];

        if ($model !== '') {
            $payload['model'] = $model;
        }

        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        // Batas keluaran & suhu bersifat opsional; hanya dikirim bila diminta pemanggil.
        if (isset($options['max_tokens']) && is_int($options['max_tokens'])) {
            $payload['max_tokens'] = $options['max_tokens'];
        }

        if (isset($options['temperature']) && is_numeric($options['temperature'])) {
            $payload['temperature'] = (float) $options['temperature'];
        }

        $hasExecutedTools = ($options['has_executed_tools'] ?? false) === true;
        $startedAt = microtime(true);
        $response = $this->send($runtime, $payload, $hasExecutedTools);

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        return $this->parseResponse($response, $messages, $model, $latencyMs);
    }

    public function testToolCall(array $options = []): LlmConnectionCheckResult
    {
        $startedAt = microtime(true);

        try {
            $result = $this->chat(
                [['role' => 'user', 'content' => self::CONNECTION_CHECK_PROMPT]],
                [self::pingTool()],
                ['has_executed_tools' => false] + $options,
            );
        } catch (LlmClientException $e) {
            // Hanya errorCode yang dikembalikan; pesan dan kunci tidak ikut keluar.
            return new LlmConnectionCheckResult(
                ok: false,
                supportsTools: false,
                errorCode: $e->errorCode,
                latencyMs: (int) round((microtime(true) - $startedAt) * 1000),
                model: null,
            );
        }

        $supportsTools = collect($result->toolCalls)->contains(fn (LlmToolCall $call): bool => $call->name === 'ping');

        return new LlmConnectionCheckResult(
            ok: true,
            supportsTools: $supportsTools,
            errorCode: null,
            latencyMs: $result->latencyMs,
            model: $result->model !== '' ? $result->model : null,
        );
    }

    /**
     * Membangun konfigurasi untuk satu panggilan. Urutan prioritas:
     * `$options` override > Setting DB (lewat AssistantRuntimeConfig) > config('assistant.*').
     * AssistantRuntimeConfig dibuat baru per panggilan agar memo DB tidak basi di Octane.
     * `allow_cloud` selalu dari config/.env (O5); override `allow_cloud` diabaikan.
     *
     * @param  array<string, mixed>  $options
     * @return array{base_url: string, model: string, api_key: ?string, timeout_connect: int, timeout_total: int, allow_cloud: bool}
     */
    private function resolveRuntime(array $options): array
    {
        $overrides = $this->runtimeOverrides($options);
        $config = new AssistantRuntimeConfig;

        $baseUrl = rtrim($this->stringOverride($overrides, 'base_url') ?? $config->baseUrl(), '/');

        return [
            'base_url' => $baseUrl,
            'model' => $this->stringOverride($overrides, 'model') ?? $config->model(),
            'api_key' => $this->resolveApiKey($overrides, $config, $baseUrl),
            'timeout_connect' => $this->intOverride($overrides, 'timeout_connect') ?? $config->timeoutConnect(),
            'timeout_total' => $this->intOverride($overrides, 'timeout_total') ?? $config->timeoutTotal(),
            'allow_cloud' => $config->allowCloud(),
        ];
    }

    /**
     * Anti-eksfiltrasi (#1180, CWE-200): bila kunci `api_key` hadir di override, nilainya dipakai apa adanya
     * (string kosong = tanpa Authorization) dan TIDAK PERNAH jatuh ke kunci tersimpan. Kunci tersimpan juga
     * tidak dipakai bila base_url efektif berbeda dari base_url tersimpan.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function resolveApiKey(array $overrides, AssistantRuntimeConfig $config, string $baseUrl): ?string
    {
        if (array_key_exists('api_key', $overrides)) {
            $explicit = $overrides['api_key'];

            return is_string($explicit) ? trim($explicit) : '';
        }

        if ($baseUrl !== rtrim($config->baseUrl(), '/')) {
            return null;
        }

        return $config->apiKey();
    }

    /**
     * Gabungkan `runtime_overrides` (array) dengan kunci datar di `$options`.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function runtimeOverrides(array $options): array
    {
        $nested = is_array($options['runtime_overrides'] ?? null) ? $options['runtime_overrides'] : [];
        $flat = array_intersect_key($options, array_flip(self::RUNTIME_OPTION_KEYS));

        unset($flat['runtime_overrides'], $flat['allow_cloud']);

        return array_merge($flat, $nested);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function stringOverride(array $overrides, string $key): ?string
    {
        $value = $overrides[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function intOverride(array $overrides, string $key): ?int
    {
        $value = $overrides[$key] ?? null;

        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : null;
    }

    /**
     * @param  array{base_url: string, model: string, api_key: ?string, timeout_connect: int, timeout_total: int, allow_cloud: bool}  $runtime
     * @param  array<string, mixed>  $payload
     */
    private function send(array $runtime, array $payload, bool $hasExecutedTools): Response
    {
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                $response = $this->request($runtime)->post($runtime['base_url'] . '/chat/completions', $payload);
            } catch (ConnectionException $e) {
                if ($attempt < self::MAX_ATTEMPTS && ! $hasExecutedTools) {
                    $this->backoff();

                    continue;
                }

                throw new LlmClientException(
                    LlmClientException::CONNECTION_ERROR,
                    'Gagal terhubung ke layanan asisten.',
                    null,
                    $e,
                );
            }

            if ($response->successful()) {
                return $response;
            }

            $status = $response->status();
            $retryable = $status === 429 || $status >= 500;

            if ($retryable && $attempt < self::MAX_ATTEMPTS && ! $hasExecutedTools) {
                $this->backoff();

                continue;
            }

            Log::warning('assistant.llm_http_error', ['status' => $status, 'attempt' => $attempt]);

            throw new LlmClientException(
                LlmClientException::HTTP_ERROR,
                "Layanan asisten mengembalikan status {$status}.",
                $status,
            );
        }
    }

    /**
     * @param  array{base_url: string, model: string, api_key: ?string, timeout_connect: int, timeout_total: int, allow_cloud: bool}  $runtime
     */
    private function request(array $runtime): PendingRequest
    {
        $request = Http::acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->connectTimeout($runtime['timeout_connect'])
            ->timeout($runtime['timeout_total']);

        if ($runtime['api_key'] !== null && $runtime['api_key'] !== '') {
            $request = $request->withToken($runtime['api_key']);
        }

        return $request;
    }

    /**
     * Backoff kecil dengan jitter (200–600 ms).
     */
    private function backoff(): void
    {
        Sleep::for(random_int(200, 600))->milliseconds();
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     */
    private function parseResponse(Response $response, array $messages, string $requestedModel, int $latencyMs): LlmResult
    {
        $body = $response->json();

        if (! is_array($body) || ! isset($body['choices'][0]['message']) || ! is_array($body['choices'][0]['message'])) {
            throw new LlmClientException(LlmClientException::INVALID_RESPONSE, 'Respons asisten tidak valid.');
        }

        $choice = $body['choices'][0];
        $message = $choice['message'];

        $content = isset($message['content']) && is_string($message['content']) ? $message['content'] : null;
        $toolCalls = $this->parseToolCalls($message['tool_calls'] ?? []);
        $finishReason = is_string($choice['finish_reason'] ?? null) ? $choice['finish_reason'] : 'unknown';
        $model = is_string($body['model'] ?? null) && $body['model'] !== '' ? $body['model'] : $requestedModel;

        return new LlmResult(
            content: $content,
            toolCalls: $toolCalls,
            finishReason: $finishReason,
            usage: $this->resolveUsage($body['usage'] ?? null, $messages, $content, $toolCalls),
            model: $model,
            latencyMs: $latencyMs,
        );
    }

    /**
     * @return list<LlmToolCall>
     *
     * @throws LlmClientException
     */
    private function parseToolCalls(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $calls = [];

        foreach ($raw as $item) {
            $name = $item['function']['name'] ?? null;
            $rawArguments = $item['function']['arguments'] ?? '{}';

            if (! is_string($name) || $name === '') {
                throw new LlmClientException(LlmClientException::INVALID_RESPONSE, 'Tool call tidak valid.');
            }

            $arguments = is_array($rawArguments) ? $rawArguments : json_decode((string) $rawArguments, true);

            if (! is_array($arguments)) {
                throw new LlmClientException(LlmClientException::INVALID_RESPONSE, 'Argumen tool call bukan JSON objek yang valid.');
            }

            $calls[] = new LlmToolCall(
                id: is_string($item['id'] ?? null) ? $item['id'] : '',
                name: $name,
                arguments: $arguments,
            );
        }

        return $calls;
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<LlmToolCall>  $toolCalls
     */
    private function resolveUsage(mixed $usage, array $messages, ?string $content, array $toolCalls): LlmUsage
    {
        if (is_array($usage) && isset($usage['prompt_tokens'], $usage['completion_tokens'])) {
            return new LlmUsage(
                tokensIn: (int) $usage['prompt_tokens'],
                tokensOut: (int) $usage['completion_tokens'],
                estimated: false,
            );
        }

        $inputChars = mb_strlen((string) json_encode($messages, JSON_UNESCAPED_UNICODE));
        $outputChars = mb_strlen((string) $content);

        foreach ($toolCalls as $call) {
            $outputChars += mb_strlen((string) json_encode($call->arguments, JSON_UNESCAPED_UNICODE));
        }

        return new LlmUsage(
            tokensIn: (int) ceil($inputChars / 4),
            tokensOut: (int) ceil($outputChars / 4),
            estimated: true,
        );
    }
}

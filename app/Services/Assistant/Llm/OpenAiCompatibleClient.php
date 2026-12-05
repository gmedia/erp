<?php

namespace App\Services\Assistant\Llm;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use stdClass;

class OpenAiCompatibleClient implements LlmClient
{
    private const CONNECTION_CHECK_PROMPT = 'Panggil tool ping sekarang.';

    private const MAX_ATTEMPTS = 2;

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

    public function __construct(
        private readonly AssistantUrlGuard $urlGuard,
    ) {}

    public function chat(array $messages, array $tools = [], array $options = []): LlmResult
    {
        $baseUrl = $this->resolveBaseUrl();
        $this->urlGuard->assertAllowed($baseUrl, (bool) config('assistant.allow_cloud'));

        $model = (string) ($options['model'] ?? config('assistant.model') ?? '');
        $payload = ['messages' => $messages];

        if ($model !== '') {
            $payload['model'] = $model;
        }

        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        $hasExecutedTools = ($options['has_executed_tools'] ?? false) === true;
        $startedAt = microtime(true);
        $response = $this->send($baseUrl, $payload, $hasExecutedTools);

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

    private function resolveBaseUrl(): string
    {
        return rtrim((string) config('assistant.base_url', ''), '/');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(string $baseUrl, array $payload, bool $hasExecutedTools): Response
    {
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                $response = $this->request()->post($baseUrl . '/chat/completions', $payload);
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

    private function request(): PendingRequest
    {
        $request = Http::acceptJson()
            ->asJson()
            ->connectTimeout((int) config('assistant.timeout_connect', 5))
            ->timeout((int) config('assistant.timeout_total', 90));

        $apiKey = (string) config('assistant.api_key', '');

        if ($apiKey !== '') {
            $request = $request->withToken($apiKey);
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

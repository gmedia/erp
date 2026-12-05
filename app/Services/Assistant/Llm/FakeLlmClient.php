<?php

namespace App\Services\Assistant\Llm;

use Closure;

/**
 * Klien deterministik untuk CI dan testing. Tidak pernah melakukan HTTP.
 */
class FakeLlmClient implements LlmClient
{
    /** @var list<LlmResult|LlmClientException|Closure(list<array<string, mixed>>, list<array<string, mixed>>, array<string, mixed>): LlmResult> */
    private array $queue = [];

    /** @var list<array{messages: list<array<string, mixed>>, tools: list<array<string, mixed>>, options: array<string, mixed>}> */
    private array $requests = [];

    private ?LlmConnectionCheckResult $connectionCheck = null;

    private string $defaultModel = 'fake-model';

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @param  array<string, mixed>  $options
     */
    public function chat(array $messages, array $tools = [], array $options = []): LlmResult
    {
        $this->requests[] = ['messages' => $messages, 'tools' => $tools, 'options' => $options];

        $next = array_shift($this->queue);

        if ($next === null) {
            return $this->defaultResult($messages);
        }

        if ($next instanceof LlmClientException) {
            throw $next;
        }

        if ($next instanceof Closure) {
            return $next($messages, $tools, $options);
        }

        return $next;
    }

    public function testToolCall(array $options = []): LlmConnectionCheckResult
    {
        $this->requests[] = ['messages' => [], 'tools' => [], 'options' => ['connection_check' => true] + $options];

        return $this->connectionCheck ?? new LlmConnectionCheckResult(
            ok: true,
            supportsTools: true,
            errorCode: null,
            latencyMs: 0,
            model: $this->defaultModel,
        );
    }

    public function pushResponse(string $content, string $finishReason = 'stop', ?LlmUsage $usage = null): self
    {
        $this->queue[] = new LlmResult(
            content: $content,
            toolCalls: [],
            finishReason: $finishReason,
            usage: $usage ?? new LlmUsage(tokensIn: 0, tokensOut: 0, estimated: true),
            model: $this->defaultModel,
            latencyMs: 0,
        );

        return $this;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function pushToolCall(string $name, array $arguments = [], string $id = 'call_fake_1'): self
    {
        $this->queue[] = new LlmResult(
            content: null,
            toolCalls: [new LlmToolCall(id: $id, name: $name, arguments: $arguments)],
            finishReason: 'tool_calls',
            usage: new LlmUsage(tokensIn: 0, tokensOut: 0, estimated: true),
            model: $this->defaultModel,
            latencyMs: 0,
        );

        return $this;
    }

    public function pushFailure(string $errorCode, string $message = 'Simulasi kegagalan.', ?int $httpStatus = null): self
    {
        $this->queue[] = new LlmClientException($errorCode, $message, $httpStatus);

        return $this;
    }

    /**
     * Antrean generik: closure menerima (messages, tools, options) dan mengembalikan LlmResult.
     */
    public function pushCallback(Closure $callback): self
    {
        $this->queue[] = $callback;

        return $this;
    }

    public function setConnectionCheckResult(LlmConnectionCheckResult $result): self
    {
        $this->connectionCheck = $result;

        return $this;
    }

    /**
     * @return list<array{messages: list<array<string, mixed>>, tools: list<array<string, mixed>>, options: array<string, mixed>}>
     */
    public function recordedRequests(): array
    {
        return $this->requests;
    }

    public function reset(): self
    {
        $this->queue = [];
        $this->requests = [];
        $this->connectionCheck = null;

        return $this;
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     */
    private function defaultResult(array $messages): LlmResult
    {
        $inputChars = mb_strlen((string) json_encode($messages, JSON_UNESCAPED_UNICODE));
        $content = 'Respons fake.';

        return new LlmResult(
            content: $content,
            toolCalls: [],
            finishReason: 'stop',
            usage: new LlmUsage(
                tokensIn: (int) ceil($inputChars / 4),
                tokensOut: (int) ceil(mb_strlen($content) / 4),
                estimated: true,
            ),
            model: $this->defaultModel,
            latencyMs: 0,
        );
    }
}

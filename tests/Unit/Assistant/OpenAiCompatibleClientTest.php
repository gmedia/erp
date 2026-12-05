<?php

use App\Services\Assistant\Llm\AssistantUrlGuard;
use App\Services\Assistant\Llm\LlmClientException;
use App\Services\Assistant\Llm\LlmToolCall;
use App\Services\Assistant\Llm\OpenAiCompatibleClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses()->group('assistant');

const ASSISTANT_TEST_BASE_URL = 'http://127.0.0.1:8080/v1';

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();

    config()->set('assistant.base_url', ASSISTANT_TEST_BASE_URL);
    config()->set('assistant.model', 'model-contoh');
    config()->set('assistant.allow_cloud', false);
    config()->set('assistant.api_key', null);
});

function assistantClient(): OpenAiCompatibleClient
{
    return new OpenAiCompatibleClient(new AssistantUrlGuard);
}

function completionBody(array $message, array $extra = []): array
{
    return array_merge([
        'model' => 'model-contoh',
        'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 7],
    ], $extra);
}

it('parses plain text content and reports provider usage', function () {
    Http::fake([
        '*/chat/completions' => Http::response(completionBody(['role' => 'assistant', 'content' => 'Halo dunia']), 200),
    ]);

    $result = assistantClient()->chat([['role' => 'user', 'content' => 'halo']]);

    expect($result->content)->toBe('Halo dunia')
        ->and($result->toolCalls)->toBe([])
        ->and($result->finishReason)->toBe('stop')
        ->and($result->usage->tokensIn)->toBe(12)
        ->and($result->usage->tokensOut)->toBe(7)
        ->and($result->usage->estimated)->toBeFalse()
        ->and($result->model)->toBe('model-contoh');
});

it('parses tool calls with valid JSON arguments', function () {
    Http::fake([
        '*/chat/completions' => Http::response(completionBody([
            'role' => 'assistant',
            'content' => null,
            'tool_calls' => [[
                'id' => 'call_1',
                'type' => 'function',
                'function' => ['name' => 'ping', 'arguments' => '{"gema":"contoh"}'],
            ]],
        ]), 200),
    ]);

    $result = assistantClient()->chat([['role' => 'user', 'content' => 'x']], [['type' => 'function']]);

    expect($result->content)->toBeNull()
        ->and($result->toolCalls)->toHaveCount(1)
        ->and($result->toolCalls[0])->toBeInstanceOf(LlmToolCall::class)
        ->and($result->toolCalls[0]->id)->toBe('call_1')
        ->and($result->toolCalls[0]->name)->toBe('ping')
        ->and($result->toolCalls[0]->arguments)->toBe(['gema' => 'contoh']);
});

it('rejects malformed JSON tool arguments with invalid_response', function () {
    Http::fake([
        '*/chat/completions' => Http::response(completionBody([
            'role' => 'assistant',
            'content' => null,
            'tool_calls' => [[
                'id' => 'call_1',
                'function' => ['name' => 'ping', 'arguments' => '{rusak'],
            ]],
        ]), 200),
    ]);

    try {
        assistantClient()->chat([['role' => 'user', 'content' => 'x']], [['type' => 'function']]);
        $this->fail('Exception diharapkan');
    } catch (LlmClientException $e) {
        expect($e->errorCode)->toBe(LlmClientException::INVALID_RESPONSE);
    }
});

it('estimates tokens with ceil(chars/4) and flags estimated when usage is missing', function () {
    Http::fake([
        '*/chat/completions' => Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'abcdefghi'], 'finish_reason' => 'stop']],
        ], 200),
    ]);

    $messages = [['role' => 'user', 'content' => 'abcd']];
    $result = assistantClient()->chat($messages);

    $inputChars = mb_strlen(json_encode($messages, JSON_UNESCAPED_UNICODE));

    expect($result->usage->estimated)->toBeTrue()
        ->and($result->usage->tokensIn)->toBe((int) ceil($inputChars / 4))
        ->and($result->usage->tokensOut)->toBe((int) ceil(9 / 4))
        ->and($result->model)->toBe('model-contoh');
});

it('retries once on 429 and succeeds on the second attempt', function () {
    Http::fake([
        '*/chat/completions' => Http::sequence()
            ->push(['error' => 'rate'], 429)
            ->push(completionBody(['role' => 'assistant', 'content' => 'ok']), 200),
    ]);

    $result = assistantClient()->chat([['role' => 'user', 'content' => 'x']]);

    expect($result->content)->toBe('ok');
    Http::assertSentCount(2);
});

it('retries once on 500 and succeeds on the second attempt', function () {
    Http::fake([
        '*/chat/completions' => Http::sequence()
            ->push(['error' => 'boom'], 500)
            ->push(completionBody(['role' => 'assistant', 'content' => 'pulih']), 200),
    ]);

    $result = assistantClient()->chat([['role' => 'user', 'content' => 'x']]);

    expect($result->content)->toBe('pulih');
    Http::assertSentCount(2);
});

it('does not retry on 400 or 401', function (int $status) {
    Http::fake([
        '*/chat/completions' => Http::response(['error' => 'x'], $status),
    ]);

    try {
        assistantClient()->chat([['role' => 'user', 'content' => 'x']]);
        $this->fail('Exception diharapkan');
    } catch (LlmClientException $e) {
        expect($e->errorCode)->toBe(LlmClientException::HTTP_ERROR)
            ->and($e->httpStatus)->toBe($status);
    }

    Http::assertSentCount(1);
})->with([400, 401]);

it('never retries when tools have already been executed', function () {
    Http::fake([
        '*/chat/completions' => Http::response(['error' => 'rate'], 429),
    ]);

    expect(fn () => assistantClient()->chat(
        [['role' => 'user', 'content' => 'x']],
        [],
        ['has_executed_tools' => true],
    ))->toThrow(LlmClientException::class);

    Http::assertSentCount(1);
});

it('sends bearer token only when api key is set and never leaks it into exceptions', function () {
    config()->set('assistant.api_key', 'rahasia-contoh-123');

    Http::fake([
        '*/chat/completions' => Http::response(['error' => 'x'], 500),
    ]);

    try {
        assistantClient()->chat([['role' => 'user', 'content' => 'x']]);
        $this->fail('Exception diharapkan');
    } catch (LlmClientException $e) {
        expect($e->getMessage())->not->toContain('rahasia-contoh-123')
            ->and($e->getTraceAsString())->not->toContain('rahasia-contoh-123');
    }

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer rahasia-contoh-123'));
});

it('omits Authorization header when api key is empty', function () {
    Http::fake([
        '*/chat/completions' => Http::response(completionBody(['role' => 'assistant', 'content' => 'ok']), 200),
    ]);

    assistantClient()->chat([['role' => 'user', 'content' => 'x']]);

    Http::assertSent(fn ($request) => ! $request->hasHeader('Authorization'));
});

it('calls the chat completions endpoint on the trimmed base url', function () {
    config()->set('assistant.base_url', 'http://127.0.0.1:8080/v1/');

    Http::fake([
        '*/chat/completions' => Http::response(completionBody(['role' => 'assistant', 'content' => 'ok']), 200),
    ]);

    assistantClient()->chat([['role' => 'user', 'content' => 'x']]);

    Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:8080/v1/chat/completions');
});

it('refuses a cloud base url when allow_cloud is false without sending any request', function () {
    config()->set('assistant.base_url', 'https://api.example.com/v1');

    Http::fake();

    try {
        assistantClient()->chat([['role' => 'user', 'content' => 'x']]);
        $this->fail('Exception diharapkan');
    } catch (LlmClientException $e) {
        expect($e->errorCode)->toBe(LlmClientException::CLOUD_DISABLED);
    }

    Http::assertNothingSent();
});

it('testToolCall reports supportsTools true when the model calls the ping tool', function () {
    Http::fake([
        '*/chat/completions' => Http::response(completionBody([
            'role' => 'assistant',
            'content' => null,
            'tool_calls' => [[
                'id' => 'call_ping',
                'function' => ['name' => 'ping', 'arguments' => '{}'],
            ]],
        ]), 200),
    ]);

    $check = assistantClient()->testToolCall();

    expect($check->ok)->toBeTrue()
        ->and($check->supportsTools)->toBeTrue()
        ->and($check->errorCode)->toBeNull();
});

it('testToolCall reports supportsTools false when the model answers without tool calls', function () {
    Http::fake([
        '*/chat/completions' => Http::response(completionBody(['role' => 'assistant', 'content' => 'tidak bisa']), 200),
    ]);

    $check = assistantClient()->testToolCall();

    expect($check->ok)->toBeTrue()
        ->and($check->supportsTools)->toBeFalse();
});

it('testToolCall fails safely with an error code and no api key leakage', function () {
    config()->set('assistant.api_key', 'rahasia-contoh-456');
    config()->set('assistant.base_url', 'https://api.example.com/v1');

    Http::fake();

    $check = assistantClient()->testToolCall();

    expect($check->ok)->toBeFalse()
        ->and($check->supportsTools)->toBeFalse()
        ->and($check->errorCode)->toBe(LlmClientException::CLOUD_DISABLED)
        ->and(json_encode($check))->not->toContain('rahasia-contoh-456');
});

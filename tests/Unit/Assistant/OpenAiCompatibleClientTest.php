<?php

use App\Assistant\AssistantSettings;
use App\Models\Setting;
use App\Services\Assistant\Llm\AssistantUrlGuard;
use App\Services\Assistant\Llm\LlmClientException;
use App\Services\Assistant\Llm\LlmToolCall;
use App\Services\Assistant\Llm\OpenAiCompatibleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class)->group('assistant');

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

/**
 * Siapkan baris Setting Asisten agar test mandiri (Setting::set melempar bila kunci belum ada).
 */
function ensureAssistantSettingRows(): void
{
    foreach (['assistant_base_url', 'assistant_model'] as $key) {
        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['group' => AssistantSettings::GROUP, 'value' => null, 'type' => 'string'],
        );
    }

    Setting::query()->updateOrCreate(
        ['key' => AssistantSettings::API_KEY],
        ['group' => AssistantSettings::GROUP, 'value' => null, 'type' => 'encrypted'],
    );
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

it('reads base_url, model and api_key from saved settings without mutating config', function () {
    ensureAssistantSettingRows();
    Setting::set('assistant_base_url', 'http://127.0.0.1:9000/v1/');
    Setting::set('assistant_model', 'model-db');
    Setting::set(AssistantSettings::API_KEY, 'rahasia-db-789');

    Http::fake([
        '*/chat/completions' => Http::response(completionBody(['role' => 'assistant', 'content' => 'ok']), 200),
    ]);

    assistantClient()->chat([['role' => 'user', 'content' => 'x']]);

    Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:9000/v1/chat/completions'
        && $request->hasHeader('Authorization', 'Bearer rahasia-db-789')
        && ($request->data()['model'] ?? null) === 'model-db');

    expect(config('assistant.base_url'))->toBe(ASSISTANT_TEST_BASE_URL)
        ->and(config('assistant.model'))->toBe('model-contoh')
        ->and(config('assistant.api_key'))->toBeNull();
});

it('applies per-call runtime overrides without mutating config and never sends them in the body', function () {
    Http::fake([
        '*/chat/completions' => Http::response(completionBody(['role' => 'assistant', 'content' => 'ok']), 200),
    ]);

    assistantClient()->chat(
        [['role' => 'user', 'content' => 'x']],
        [],
        [
            'runtime_overrides' => [
                'base_url' => 'http://127.0.0.1:7000/v1',
                'model' => 'model-override',
                'api_key' => 'rahasia-override-321',
            ],
        ],
    );

    Http::assertSent(function ($request) {
        $body = $request->data();

        return $request->url() === 'http://127.0.0.1:7000/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer rahasia-override-321')
            && $body['model'] === 'model-override'
            && ! array_key_exists('api_key', $body)
            && ! array_key_exists('base_url', $body)
            && ! array_key_exists('runtime_overrides', $body)
            && ! str_contains(json_encode($body), 'rahasia-override-321');
    });

    expect(config('assistant.base_url'))->toBe(ASSISTANT_TEST_BASE_URL)
        ->and(config('assistant.model'))->toBe('model-contoh')
        ->and(config('assistant.api_key'))->toBeNull();
});

it('keeps allow_cloud locked to config even when the db base_url is a public host', function () {
    ensureAssistantSettingRows();
    config()->set('assistant.allow_cloud', false);
    Setting::set('assistant_base_url', 'https://api.example.com/v1');

    Http::fake();

    try {
        assistantClient()->chat([['role' => 'user', 'content' => 'x']]);
        $this->fail('Exception diharapkan');
    } catch (LlmClientException $e) {
        expect($e->errorCode)->toBe(LlmClientException::CLOUD_DISABLED);
    }

    Http::assertNothingSent();
});

it('ignores an allow_cloud override and keeps the config lock', function () {
    config()->set('assistant.allow_cloud', false);

    Http::fake();

    expect(fn () => assistantClient()->chat(
        [['role' => 'user', 'content' => 'x']],
        [],
        [
            'runtime_overrides' => [
                'base_url' => 'https://api.example.com/v1',
                'allow_cloud' => true,
            ],
        ],
    ))->toThrow(LlmClientException::class);

    Http::assertNothingSent();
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

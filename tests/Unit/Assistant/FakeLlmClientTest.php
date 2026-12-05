<?php

use App\Services\Assistant\Llm\FakeLlmClient;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Llm\LlmClientException;
use App\Services\Assistant\Llm\LlmConnectionCheckResult;
use App\Services\Assistant\Llm\OpenAiCompatibleClient;

uses()->group('assistant');

it('resolves LlmClient to FakeLlmClient in the testing environment', function () {
    expect(app()->environment('testing'))->toBeTrue()
        ->and(app(LlmClient::class))->toBeInstanceOf(FakeLlmClient::class);
});

it('resolves LlmClient to FakeLlmClient when the assistant driver is fake', function () {
    config()->set('assistant.driver', 'fake');

    expect(app(LlmClient::class))->toBeInstanceOf(FakeLlmClient::class);
});

it('keeps the OpenAiCompatibleClient class available for production wiring', function () {
    expect(app(OpenAiCompatibleClient::class))->toBeInstanceOf(OpenAiCompatibleClient::class);
});

it('returns queued responses in order and records each request', function () {
    $fake = new FakeLlmClient;
    $fake->pushResponse('pertama')->pushResponse('kedua');

    $first = $fake->chat([['role' => 'user', 'content' => 'a']], [], ['k' => 1]);
    $second = $fake->chat([['role' => 'user', 'content' => 'b']]);

    expect($first->content)->toBe('pertama')
        ->and($second->content)->toBe('kedua')
        ->and($fake->recordedRequests())->toHaveCount(2)
        ->and($fake->recordedRequests()[0]['messages'][0]['content'])->toBe('a')
        ->and($fake->recordedRequests()[0]['options'])->toBe(['k' => 1]);
});

it('returns a queued tool call', function () {
    $fake = new FakeLlmClient;
    $fake->pushToolCall('ping', ['gema' => 'contoh']);

    $result = $fake->chat([['role' => 'user', 'content' => 'x']]);

    expect($result->content)->toBeNull()
        ->and($result->finishReason)->toBe('tool_calls')
        ->and($result->toolCalls[0]->name)->toBe('ping')
        ->and($result->toolCalls[0]->arguments)->toBe(['gema' => 'contoh']);
});

it('throws a queued failure with its error code', function () {
    $fake = new FakeLlmClient;
    $fake->pushFailure(LlmClientException::CONNECTION_ERROR, 'putus', null);

    expect(fn () => $fake->chat([['role' => 'user', 'content' => 'x']]))
        ->toThrow(LlmClientException::class);
});

it('returns a deterministic default result with estimated usage when the queue is empty', function () {
    $result = (new FakeLlmClient)->chat([['role' => 'user', 'content' => 'halo']]);

    expect($result->content)->toBe('Respons fake.')
        ->and($result->usage->estimated)->toBeTrue()
        ->and($result->usage->tokensIn)->toBeGreaterThan(0)
        ->and($result->usage->tokensOut)->toBeGreaterThan(0);
});

it('uses a configured connection check result for testToolCall', function () {
    $fake = (new FakeLlmClient)->setConnectionCheckResult(
        new LlmConnectionCheckResult(ok: true, supportsTools: false, errorCode: null, latencyMs: 3),
    );

    $check = $fake->testToolCall();

    expect($check->supportsTools)->toBeFalse()
        ->and($check->latencyMs)->toBe(3);
});

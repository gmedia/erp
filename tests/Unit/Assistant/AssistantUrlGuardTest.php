<?php

use App\Services\Assistant\Llm\AssistantUrlGuard;
use App\Services\Assistant\Llm\LlmClientException;

uses()->group('assistant');

it('allows local and private hosts when cloud is disabled', function (string $url) {
    (new AssistantUrlGuard)->assertAllowed($url, false);

    expect(true)->toBeTrue();
})->with([
    'http://127.0.0.1:8080/v1',
    'http://192.168.1.10:8000/v1',
    'http://llm:8000/v1',
    'http://ollama:11434/v1',
    'http://localhost:11434/v1',
    'http://10.1.2.3/v1',
    'http://172.16.5.4/v1',
    'http://[::1]:8000/v1',
]);

it('refuses public hosts when cloud is disabled', function (string $url) {
    (new AssistantUrlGuard)->assertAllowed($url, false);
})->with([
    'https://api.example.com/v1',
    'http://api.example.com/v1',
    'https://8.8.8.8/v1',
    'https://[2001:4860:4860::8888]/v1',
])->throws(LlmClientException::class);

it('reports assistant.cloud_disabled for a public host while cloud is disabled', function () {
    try {
        (new AssistantUrlGuard)->assertAllowed('https://api.example.com/v1', false);
        $this->fail('Exception diharapkan');
    } catch (LlmClientException $e) {
        expect($e->errorCode)->toBe(LlmClientException::CLOUD_DISABLED);
    }
});

it('allows public https when cloud is enabled', function () {
    (new AssistantUrlGuard)->assertAllowed('https://api.example.com/v1', true);

    expect(true)->toBeTrue();
});

it('still refuses public plain http when cloud is enabled', function () {
    (new AssistantUrlGuard)->assertAllowed('http://api.example.com/v1', true);
})->throws(LlmClientException::class);

it('rejects unsupported schemes and malformed urls as invalid_url', function (string $url) {
    try {
        (new AssistantUrlGuard)->assertAllowed($url, true);
        $this->fail('Exception diharapkan');
    } catch (LlmClientException $e) {
        expect($e->errorCode)->toBe(LlmClientException::INVALID_URL);
    }
})->with([
    'ftp://127.0.0.1/v1',
    'file:///etc/passwd',
    'bukan-url',
    '',
]);

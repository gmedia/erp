<?php

use App\Assistant\AssistantSettings;
use App\Health\Checks\AssistantProviderCheck;
use App\Models\Setting;
use App\Services\Assistant\AssistantConnectionTester;
use App\Services\Assistant\Llm\FakeLlmClient;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Llm\LlmClientException;
use App\Services\Assistant\Llm\LlmConnectionCheckResult;
use App\Services\Assistant\Llm\LlmResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('assistant');

const ASSISTANT_TEST_SECRET = 'sk-rahasia-uji-0000';

/**
 * Siapkan pengaturan Asisten tersimpan. Tidak memakai seeder agar setiap test mandiri.
 */
function seedAssistantConnection(string $mode = AssistantSettings::MODE_LLM, bool $enabled = true): void
{
    Setting::query()->updateOrCreate(
        ['key' => 'assistant_enabled'],
        ['group' => AssistantSettings::GROUP, 'value' => $enabled ? '1' : '0', 'type' => 'boolean'],
    );
    Setting::query()->updateOrCreate(
        ['key' => 'assistant_mode'],
        ['group' => AssistantSettings::GROUP, 'value' => $mode, 'type' => 'string'],
    );
    Setting::query()->updateOrCreate(
        ['key' => 'assistant_base_url'],
        ['group' => AssistantSettings::GROUP, 'value' => 'http://llm.internal:8000/v1', 'type' => 'string'],
    );
    Setting::query()->updateOrCreate(
        ['key' => 'assistant_model'],
        ['group' => AssistantSettings::GROUP, 'value' => 'model-uji', 'type' => 'string'],
    );
    Setting::query()->updateOrCreate(
        ['key' => 'assistant_supports_tools'],
        ['group' => AssistantSettings::GROUP, 'value' => '0', 'type' => 'boolean'],
    );
    Setting::query()->updateOrCreate(
        ['key' => AssistantSettings::API_KEY],
        ['group' => AssistantSettings::GROUP, 'value' => null, 'type' => 'encrypted'],
    );
}

/**
 * Ganti LlmClient di container dengan FakeLlmClient yang sudah diisi perilaku uji.
 */
function bindFakeAssistantClient(FakeLlmClient $fake): FakeLlmClient
{
    app()->instance(LlmClient::class, $fake);

    return $fake;
}

function assistantProbeCount(FakeLlmClient $fake): int
{
    return collect($fake->recordedRequests())
        ->filter(fn (array $request): bool => ($request['options']['connection_check'] ?? false) === true)
        ->count();
}

beforeEach(function () {
    Cache::flush();
});

describe('POST /api/admin-settings/test-assistant', function () {
    test('provider calling the dummy tool reports supports_tools true', function () {
        seedAssistantConnection();
        $fake = bindFakeAssistantClient(new FakeLlmClient);
        $fake->setConnectionCheckResult(new LlmConnectionCheckResult(
            ok: true,
            supportsTools: true,
            errorCode: null,
            latencyMs: 42,
            model: 'model-uji',
        ));

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $response = $this->postJson('/api/admin-settings/test-assistant');

        $response->assertOk()
            ->assertJson([
                'ok' => true,
                'status' => 'ok',
                'supports_tools' => true,
                'latency_ms' => 42,
                'model' => 'model-uji',
            ]);

        expect(Setting::get('assistant_supports_tools'))->toBeTrue();
    });

    test('provider replying without a tool call reports supports_tools false', function () {
        seedAssistantConnection();
        $fake = bindFakeAssistantClient(new FakeLlmClient);
        $fake->setConnectionCheckResult(new LlmConnectionCheckResult(
            ok: true,
            supportsTools: false,
            errorCode: null,
            latencyMs: 17,
            model: 'model-uji',
        ));

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $response = $this->postJson('/api/admin-settings/test-assistant');

        $response->assertOk()
            ->assertJson([
                'ok' => true,
                'status' => 'no_tool_support',
                'supports_tools' => false,
            ]);

        expect(Setting::get('assistant_supports_tools'))->toBeFalse();
    });

    test('provider failure returns a safe error without leaking the api key', function () {
        seedAssistantConnection();
        $fake = bindFakeAssistantClient(new FakeLlmClient);
        $fake->setConnectionCheckResult(new LlmConnectionCheckResult(
            ok: false,
            supportsTools: false,
            errorCode: LlmClientException::HTTP_ERROR,
            latencyMs: 5,
            model: null,
        ));

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $response = $this->postJson('/api/admin-settings/test-assistant', [
            'api_key' => ASSISTANT_TEST_SECRET,
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'status' => 'failed',
                'supports_tools' => false,
                'error_code' => LlmClientException::HTTP_ERROR,
            ]);

        expect($response->getContent())->not->toContain(ASSISTANT_TEST_SECRET);
    });

    test('exception from the provider is masked and never echoes the api key', function () {
        seedAssistantConnection();
        app()->instance(LlmClient::class, new class implements LlmClient
        {
            public function chat(array $messages, array $tools = [], array $options = []): LlmResult
            {
                throw new RuntimeException('tidak dipakai');
            }

            public function testToolCall(array $options = []): LlmConnectionCheckResult
            {
                throw new RuntimeException('bocor: ' . ASSISTANT_TEST_SECRET);
            }
        });

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $response = $this->postJson('/api/admin-settings/test-assistant', [
            'api_key' => ASSISTANT_TEST_SECRET,
        ]);

        $response->assertStatus(422)->assertJson(['ok' => false, 'status' => 'failed']);
        expect($response->getContent())->not->toContain(ASSISTANT_TEST_SECRET);
    });

    test('user without admin_setting.edit gets 403', function () {
        seedAssistantConnection();
        bindFakeAssistantClient(new FakeLlmClient);

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting']), ['*']);

        $this->postJson('/api/admin-settings/test-assistant')->assertForbidden();
    });
});

describe('AssistantConnectionTester tanpa mutasi config global', function () {
    test('override uji tidak mengubah config assistant sebelum atau sesudah panggilan', function () {
        seedAssistantConnection();
        config()->set('assistant.base_url', 'http://config.internal:1111/v1');
        config()->set('assistant.model', 'model-config');
        config()->set('assistant.api_key', 'kunci-config-999');

        $fake = bindFakeAssistantClient(new FakeLlmClient);
        $fake->setConnectionCheckResult(new LlmConnectionCheckResult(true, true, null, 3, 'model-uji'));

        $result = app(AssistantConnectionTester::class)->test([
            'base_url' => 'http://uji.internal:2222/v1',
            'model' => 'model-uji-override',
            'api_key' => ASSISTANT_TEST_SECRET,
        ]);

        expect($result->ok)->toBeTrue()
            ->and(json_encode($result->toArray()))->not->toContain(ASSISTANT_TEST_SECRET)
            ->and(config('assistant.base_url'))->toBe('http://config.internal:1111/v1')
            ->and(config('assistant.model'))->toBe('model-config')
            ->and(config('assistant.api_key'))->toBe('kunci-config-999');

        $recorded = collect($fake->recordedRequests())
            ->first(fn (array $r): bool => ($r['options']['connection_check'] ?? false) === true);

        expect($recorded['options']['runtime_overrides']['base_url'] ?? null)->toBe('http://uji.internal:2222/v1')
            ->and($recorded['options']['runtime_overrides']['api_key'] ?? null)->toBe(ASSISTANT_TEST_SECRET);
    });

    test('exception saat uji dengan override tetap memulihkan config dan tidak membocorkan api key', function () {
        seedAssistantConnection();
        config()->set('assistant.base_url', 'http://config.internal:1111/v1');
        config()->set('assistant.api_key', 'kunci-config-999');

        app()->instance(LlmClient::class, new class implements LlmClient
        {
            public function chat(array $messages, array $tools = [], array $options = []): LlmResult
            {
                throw new RuntimeException('tidak dipakai');
            }

            public function testToolCall(array $options = []): LlmConnectionCheckResult
            {
                throw new RuntimeException('bocor: ' . ASSISTANT_TEST_SECRET);
            }
        });

        $result = app(AssistantConnectionTester::class)->test([
            'base_url' => 'http://uji.internal:2222/v1',
            'api_key' => ASSISTANT_TEST_SECRET,
        ]);

        expect($result->ok)->toBeFalse()
            ->and(json_encode($result->toArray()))->not->toContain(ASSISTANT_TEST_SECRET)
            ->and(config('assistant.base_url'))->toBe('http://config.internal:1111/v1')
            ->and(config('assistant.api_key'))->toBe('kunci-config-999');
    });
});

describe('assistant_provider health check', function () {
    test('does not call the llm when assistant is disabled', function () {
        seedAssistantConnection(AssistantSettings::MODE_LLM, enabled: false);
        $fake = bindFakeAssistantClient(new FakeLlmClient);

        $result = (new AssistantProviderCheck)->run();

        expect((string) $result->status)->toBe('ok');
        expect(assistantProbeCount($fake))->toBe(0);
    });

    test('does not call the llm when mode is not llm', function () {
        seedAssistantConnection(AssistantSettings::MODE_GUIDE_ONLY);
        $fake = bindFakeAssistantClient(new FakeLlmClient);

        $result = (new AssistantProviderCheck)->run();

        expect((string) $result->status)->toBe('ok');
        expect(assistantProbeCount($fake))->toBe(0);
    });

    test('probes the llm in llm mode and caches the result for the next run', function () {
        seedAssistantConnection();
        $fake = bindFakeAssistantClient(new FakeLlmClient);
        $fake->setConnectionCheckResult(new LlmConnectionCheckResult(
            ok: true,
            supportsTools: true,
            errorCode: null,
            latencyMs: 9,
            model: 'model-uji',
        ));

        $first = (new AssistantProviderCheck)->run();
        $second = (new AssistantProviderCheck)->run();

        expect((string) $first->status)->toBe('ok');
        expect((string) $second->status)->toBe('ok');
        expect(assistantProbeCount($fake))->toBe(1);
    });

    test('cache entry expires after ten minutes', function () {
        seedAssistantConnection();
        $fake = bindFakeAssistantClient(new FakeLlmClient);
        $fake->setConnectionCheckResult(new LlmConnectionCheckResult(true, true, null, 3, 'model-uji'));

        (new AssistantProviderCheck)->run();
        $this->travel(AssistantConnectionTester::CACHE_TTL_SECONDS + 1)->seconds();
        (new AssistantProviderCheck)->run();

        expect(assistantProbeCount($fake))->toBe(2);
    });

    test('changing the connection configuration invalidates the cached probe', function () {
        seedAssistantConnection();
        $fake = bindFakeAssistantClient(new FakeLlmClient);
        $fake->setConnectionCheckResult(new LlmConnectionCheckResult(true, true, null, 3, 'model-uji'));

        (new AssistantProviderCheck)->run();

        Setting::set('assistant_model', 'model-lain');

        (new AssistantProviderCheck)->run();

        expect(assistantProbeCount($fake))->toBe(2);
    });

    test('a manual test-assistant run clears the cached probe', function () {
        seedAssistantConnection();
        $fake = bindFakeAssistantClient(new FakeLlmClient);
        $fake->setConnectionCheckResult(new LlmConnectionCheckResult(true, true, null, 3, 'model-uji'));

        (new AssistantProviderCheck)->run();

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);
        $this->postJson('/api/admin-settings/test-assistant')->assertOk();

        (new AssistantProviderCheck)->run();

        expect(assistantProbeCount($fake))->toBe(3);
    });

    test('provider error fails cleanly without leaking the api key', function () {
        seedAssistantConnection();
        Setting::set(AssistantSettings::API_KEY, ASSISTANT_TEST_SECRET);
        $fake = bindFakeAssistantClient(new FakeLlmClient);
        $fake->setConnectionCheckResult(new LlmConnectionCheckResult(
            ok: false,
            supportsTools: false,
            errorCode: LlmClientException::CONNECTION_ERROR,
            latencyMs: 2,
            model: null,
        ));

        $result = (new AssistantProviderCheck)->run();

        expect((string) $result->status)->toBe('failed');
        expect($result->getNotificationMessage())->not->toContain(ASSISTANT_TEST_SECRET);
        expect(json_encode($result->meta))->not->toContain(ASSISTANT_TEST_SECRET);
    });
});

describe('Dockerfile', function () {
    test('composer stage copies the docs directory', function () {
        $dockerfile = file_get_contents(base_path('docker/dist/http/Dockerfile'));

        expect($dockerfile)->toContain('COPY docs ./docs');
    });
});

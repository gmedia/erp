<?php

use App\Assistant\AssistantSettings;
use App\Models\Setting;
use App\Services\Assistant\Llm\FakeLlmClient;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Llm\LlmClientException;
use App\Services\Assistant\Llm\LlmConnectionCheckResult;
use App\Services\Assistant\Llm\LlmResult;
use App\Services\Assistant\Llm\LlmUsage;
use App\Services\Assistant\Llm\OpenAiCompatibleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('assistant');

const ASSISTANT_CHAT_TEST_SECRET = 'sk-rahasia-chat-0000';

/**
 * Setiap test menyiapkan konfigurasi sendiri agar mandiri dan tidak bergantung urutan.
 */
function seedAssistantChatConnection(): void
{
    Setting::query()->updateOrCreate(
        ['key' => 'assistant_enabled'],
        ['group' => AssistantSettings::GROUP, 'value' => '1', 'type' => 'boolean'],
    );
    Setting::query()->updateOrCreate(
        ['key' => 'assistant_mode'],
        ['group' => AssistantSettings::GROUP, 'value' => AssistantSettings::MODE_LLM, 'type' => 'string'],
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
        ['key' => AssistantSettings::API_KEY],
        ['group' => AssistantSettings::GROUP, 'value' => null, 'type' => 'encrypted'],
    );
}

function bindFakeChatClient(FakeLlmClient $fake): FakeLlmClient
{
    app()->instance(LlmClient::class, $fake);

    return $fake;
}

function chatTestUsage(int $in, int $out): LlmUsage
{
    return new LlmUsage(tokensIn: $in, tokensOut: $out, estimated: false);
}

beforeEach(function () {
    Cache::flush();
});

describe('POST /api/admin-settings/test-assistant-chat', function () {
    test('sukses memakai konfigurasi tersimpan dan mengembalikan balasan model', function () {
        seedAssistantChatConnection();
        $fake = bindFakeChatClient(new FakeLlmClient);
        $fake->pushResponse('Halo, saya siap membantu.', 'stop', chatTestUsage(12, 7));

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $response = $this->postJson('/api/admin-settings/test-assistant-chat', [
            'prompt' => 'Halo, apakah Anda bisa membaca pesan ini?',
        ]);

        $response->assertOk()
            ->assertJson([
                'ok' => true,
                'reply' => 'Halo, saya siap membantu.',
                'finish_reason' => 'stop',
                'usage' => ['input_tokens' => 12, 'output_tokens' => 7],
                'error_code' => null,
                'message' => 'assistant.test_chat.success',
            ]);

        $request = $fake->recordedRequests()[0];
        expect($request['tools'])->toBe([])
            ->and($request['options']['max_tokens'])->toBe(256)
            ->and($request['options']['temperature'])->toBe(0.2)
            ->and($request['options']['runtime_overrides']['base_url'])->toBe('http://llm.internal:8000/v1')
            ->and($request['options']['runtime_overrides']['model'])->toBe('model-uji');
    });

    test('override form yang belum disimpan menang atas konfigurasi tersimpan', function () {
        seedAssistantChatConnection();
        $fake = bindFakeChatClient(new FakeLlmClient);
        $fake->pushResponse('ok');

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $this->postJson('/api/admin-settings/test-assistant-chat', [
            'prompt' => 'uji',
            'base_url' => 'http://override.internal:9000/v1',
            'model' => 'model-form',
        ])->assertOk();

        $overrides = $fake->recordedRequests()[0]['options']['runtime_overrides'];
        expect($overrides['base_url'])->toBe('http://override.internal:9000/v1')
            ->and($overrides['model'])->toBe('model-form');
    });

    test('tidak membuat baris percakapan maupun turn asisten', function () {
        seedAssistantChatConnection();
        bindFakeChatClient(new FakeLlmClient)->pushResponse('ok');

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $this->postJson('/api/admin-settings/test-assistant-chat', ['prompt' => 'uji'])->assertOk();

        expect(DB::table('assistant_conversations')->count())->toBe(0);
    });

    test('api_key tidak pernah bocor walau balasan model memantulkannya', function () {
        seedAssistantChatConnection();
        $fake = bindFakeChatClient(new FakeLlmClient);
        $fake->pushResponse('Kunci Anda: ' . ASSISTANT_CHAT_TEST_SECRET);

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $response = $this->postJson('/api/admin-settings/test-assistant-chat', [
            'prompt' => 'uji',
            'assistant_api_key' => ASSISTANT_CHAT_TEST_SECRET,
        ]);

        $response->assertOk();
        expect($response->getContent())->not->toContain(ASSISTANT_CHAT_TEST_SECRET)
            ->and($response->json('reply'))->toContain('[kredensial disembunyikan]');
    });

    test('cloud_disabled mengembalikan 422 dengan kode stabil', function () {
        seedAssistantChatConnection();
        $fake = bindFakeChatClient(new FakeLlmClient);
        $fake->pushFailure(LlmClientException::CLOUD_DISABLED, 'host publik');

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $this->postJson('/api/admin-settings/test-assistant-chat', ['prompt' => 'uji'])
            ->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'reply' => null,
                'usage' => null,
                'error_code' => LlmClientException::CLOUD_DISABLED,
                'message' => LlmClientException::CLOUD_DISABLED,
            ]);
    });

    test('error koneksi dan http menghasilkan 422 tanpa membocorkan api_key', function (string $errorCode) {
        seedAssistantChatConnection();
        $fake = bindFakeChatClient(new FakeLlmClient);
        $fake->pushFailure($errorCode, 'pesan mentah dengan ' . ASSISTANT_CHAT_TEST_SECRET);

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $response = $this->postJson('/api/admin-settings/test-assistant-chat', [
            'prompt' => 'uji',
            'assistant_api_key' => ASSISTANT_CHAT_TEST_SECRET,
        ]);

        $response->assertStatus(422)->assertJson(['ok' => false, 'error_code' => $errorCode]);
        expect($response->getContent())->not->toContain(ASSISTANT_CHAT_TEST_SECRET);
    })->with([
        'koneksi' => [LlmClientException::CONNECTION_ERROR],
        'http (auth/rate limit)' => [LlmClientException::HTTP_ERROR],
        'url tidak valid' => [LlmClientException::INVALID_URL],
    ]);

    test('exception umum dipetakan ke connection_error tanpa pesan mentah', function () {
        seedAssistantChatConnection();
        app()->instance(LlmClient::class, new class implements LlmClient
        {
            public function chat(array $messages, array $tools = [], array $options = []): LlmResult
            {
                throw new RuntimeException('bocor: ' . ASSISTANT_CHAT_TEST_SECRET);
            }

            public function testToolCall(array $options = []): LlmConnectionCheckResult
            {
                throw new RuntimeException('tidak dipakai');
            }
        });

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $response = $this->postJson('/api/admin-settings/test-assistant-chat', [
            'prompt' => 'uji',
            'assistant_api_key' => ASSISTANT_CHAT_TEST_SECRET,
        ]);

        $response->assertStatus(422)->assertJson(['ok' => false, 'error_code' => LlmClientException::CONNECTION_ERROR]);
        expect($response->getContent())->not->toContain(ASSISTANT_CHAT_TEST_SECRET);
    });

    test('validasi prompt kosong dan terlalu panjang menghasilkan 422', function (array $payload) {
        seedAssistantChatConnection();
        bindFakeChatClient(new FakeLlmClient);

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $this->postJson('/api/admin-settings/test-assistant-chat', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prompt']);
    })->with([
        'prompt kosong' => [['prompt' => '']],
        'prompt tidak ada' => [[]],
        'prompt lebih dari 500 karakter' => [['prompt' => str_repeat('a', 501)]],
    ]);

    test('base_url dengan skema selain http/https ditolak 422', function () {
        seedAssistantChatConnection();
        bindFakeChatClient(new FakeLlmClient);

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $this->postJson('/api/admin-settings/test-assistant-chat', [
            'prompt' => 'uji',
            'base_url' => 'ftp://llm.internal/v1',
        ])->assertStatus(422)->assertJsonValidationErrors(['base_url']);
    });

    test('host publik ditolak cloud_disabled lewat guard nyata tanpa mengirim HTTP', function () {
        config()->set('assistant.allow_cloud', false);
        seedAssistantChatConnection();
        Setting::query()->updateOrCreate(
            ['key' => 'assistant_base_url'],
            ['group' => AssistantSettings::GROUP, 'value' => 'https://api.penyedia-publik.contoh/v1', 'type' => 'string'],
        );
        app()->forgetInstance(LlmClient::class);
        app()->bind(LlmClient::class, OpenAiCompatibleClient::class);
        Http::fake();

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

        $this->postJson('/api/admin-settings/test-assistant-chat', ['prompt' => 'uji'])
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'error_code' => LlmClientException::CLOUD_DISABLED]);

        Http::assertNothingSent();
    });

    test('user tanpa admin_setting.edit mendapat 403', function () {
        seedAssistantChatConnection();
        bindFakeChatClient(new FakeLlmClient);

        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting']), ['*']);

        $this->postJson('/api/admin-settings/test-assistant-chat', ['prompt' => 'uji'])
            ->assertForbidden();
    });
});

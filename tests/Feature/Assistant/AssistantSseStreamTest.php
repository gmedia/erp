<?php

use App\Assistant\AssistantSettings;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\AssistantSseStreamResponder;
use App\Services\Assistant\AssistantTurnStreamBuffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('assistant');

beforeEach(function () {
    Cache::flush();
    config(['assistant.lock_store' => '', 'assistant.sse_enabled' => true]);
});

/**
 * Simpan satu setting Asisten untuk test ini saja.
 */
function sseAssistantSetting(string $key, mixed $value, string $type = 'string'): void
{
    Setting::query()->updateOrCreate(
        ['key' => $key],
        ['group' => AssistantSettings::GROUP, 'value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value, 'type' => $type],
    );
}

/**
 * Buat user dengan Employee dan izin yang diberikan (tiap test membuat datanya sendiri).
 *
 * @param  list<string>  $permissions
 */
function sseAssistantUser(array $permissions = ['assistant.use']): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    foreach ($permissions as $name) {
        $permission = Permission::query()->firstOrCreate(['name' => $name], ['guard_name' => 'web']);
        $employee->permissions()->attach($permission->id);
    }

    return $user;
}

/**
 * Percakapan + pesan user (done) + pesan asisten dengan status sesuai argumen.
 *
 * @return array{conversation: AssistantConversation, assistant_message: AssistantMessage}
 */
function sseAssistantTurn(User $owner, string $assistantStatus = AssistantMessage::STATUS_RUNNING): array
{
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id, 'title' => 'Judul']);

    AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $owner->id,
        'role' => AssistantMessage::ROLE_USER,
        'content' => 'Pertanyaan',
        'status' => AssistantMessage::STATUS_DONE,
    ]);

    $assistantMessage = AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $owner->id,
        'role' => AssistantMessage::ROLE_ASSISTANT,
        'content' => 'Jawaban',
        'status' => $assistantStatus,
    ]);

    return ['conversation' => $conversation, 'assistant_message' => $assistantMessage];
}

/**
 * Parse frame SSE menjadi daftar blok: setiap blok berisi baris field (id, event, retry, data).
 *
 * @return list<array<string, string>>
 */
function sseFrames(string $body): array
{
    $frames = [];

    foreach (array_filter(explode("\n\n", trim($body)), fn (string $block): bool => $block !== '') as $block) {
        $frame = [];

        foreach (explode("\n", $block) as $line) {
            [$field, $value] = array_pad(explode(': ', $line, 2), 2, '');
            $frame[$field] = $value;
        }

        $frames[] = $frame;
    }

    return $frames;
}

// ---------------------------------------------------------------------------
// Opt-in & negosiasi transport
// ---------------------------------------------------------------------------

test('default sse_enabled false: Accept text/event-stream dan transport=sse tetap JSON polling', function () {
    config(['assistant.sse_enabled' => false]);

    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $ulid = (string) $turn['assistant_message']->ulid;
    Sanctum::actingAs($owner);

    $this->withHeaders(['Accept' => 'text/event-stream'])
        ->getJson('/api/assistant/messages/' . $ulid . '/stream')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('finished', false);

    $this->getJson('/api/assistant/messages/' . $ulid . '/stream?transport=sse')
        ->assertOk()
        ->assertJsonPath('finished', false);
});

test('GET status menampilkan sse_enabled false secara default dan true saat diaktifkan', function () {
    $owner = sseAssistantUser();
    Sanctum::actingAs($owner);

    config(['assistant.sse_enabled' => false]);
    $this->getJson('/api/assistant/status')
        ->assertOk()
        ->assertJsonPath('sse_enabled', false)
        ->assertJsonStructure(['enabled', 'mode', 'supports_tools', 'quota', 'suggested_prompts']);

    config(['assistant.sse_enabled' => true]);
    $this->getJson('/api/assistant/status')
        ->assertOk()
        ->assertJsonPath('sse_enabled', true);
});

test('sse_enabled true: Accept application/json tetap JSON polling', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->withHeaders(['Accept' => 'application/json'])
        ->getJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('finished', false);
});

test('sse_enabled true: transport=json dengan Accept text/event-stream tetap JSON polling', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->withHeaders(['Accept' => 'text/event-stream'])
        ->getJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream?transport=json')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('finished', false);
});

test('Accept */* tidak memicu SSE', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->withHeaders(['Accept' => '*/*'])
        ->getJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json');
});

test('transport tidak valid ditolak 422', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->getJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream?transport=websocket')
        ->assertUnprocessable();
});

// ---------------------------------------------------------------------------
// Header & replay
// ---------------------------------------------------------------------------

test('sse_enabled true + Accept text/event-stream: header SSE lengkap', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    Sanctum::actingAs($owner);

    $response = $this->withHeaders(['Accept' => 'text/event-stream'])
        ->get('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream');

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8')
        ->assertHeader('X-Accel-Buffering', 'no');

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

test('?transport=sse memilih SSE dengan header yang sama', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    Sanctum::actingAs($owner);

    $this->get('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream?transport=sse')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8')
        ->assertHeader('X-Accel-Buffering', 'no');
});

test('replay event berurutan setelah ?after= dan Last-Event-ID, mengabaikan Last-Event-ID tidak valid', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $ulid = (string) $turn['assistant_message']->ulid;
    $buffer = app(AssistantTurnStreamBuffer::class);

    $buffer->append($ulid, 'started', ['message_ulid' => $ulid]);
    $buffer->append($ulid, 'tool', ['tool' => 'asset_lookup', 'status' => 'ok']);
    $buffer->append($ulid, 'delta', ['text' => 'Halo']);
    $buffer->append($ulid, 'delta', ['text' => 'Dunia']);
    Sanctum::actingAs($owner);

    // Last-Event-ID (2) lebih besar dari ?after=1 -> replay mulai seq 3.
    $body = $this->withHeaders(['Accept' => 'text/event-stream', 'Last-Event-ID' => '2'])
        ->get('/api/assistant/messages/' . $ulid . '/stream?after=1')
        ->streamedContent();

    $ids = array_values(array_filter(array_column(sseFrames($body), 'id')));
    expect($ids)->toBe(['3', '4']);

    // Header tidak valid diabaikan tanpa HTTP 500.
    $invalid = $this->withHeaders(['Accept' => 'text/event-stream', 'Last-Event-ID' => 'invalid-abc'])
        ->get('/api/assistant/messages/' . $ulid . '/stream?after=2')
        ->streamedContent();

    expect(array_values(array_filter(array_column(sseFrames($invalid), 'id'))))->toBe(['3', '4']);
});

test('Last-Event-ID negatif atau kosong tidak menurunkan after', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $ulid = (string) $turn['assistant_message']->ulid;
    $buffer = app(AssistantTurnStreamBuffer::class);

    $buffer->append($ulid, 'started', []);
    $buffer->append($ulid, 'delta', ['text' => 'A']);
    Sanctum::actingAs($owner);

    foreach (['-1', ''] as $lastEventId) {
        $body = $this->withHeaders(['Accept' => 'text/event-stream', 'Last-Event-ID' => $lastEventId])
            ->get('/api/assistant/messages/' . $ulid . '/stream?after=1')
            ->streamedContent();

        expect(array_values(array_filter(array_column(sseFrames($body), 'id'))))->toBe(['2']);
    }
});

// ---------------------------------------------------------------------------
// Terminal & hold
// ---------------------------------------------------------------------------

test('pesan terminal menguras sisa event lalu mengirim done lengkap tanpa menunggu hold', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    $buffer = app(AssistantTurnStreamBuffer::class);

    $buffer->append($ulid, 'started', []);
    $buffer->append($ulid, 'delta', ['text' => 'Jawaban']);
    $buffer->append($ulid, 'done', ['finish_reason' => 'stop']);
    Sanctum::actingAs($owner);

    $startedAt = microtime(true);
    $body = $this->withHeaders(['Accept' => 'text/event-stream'])
        ->get('/api/assistant/messages/' . $ulid . '/stream')
        ->streamedContent();
    $elapsed = microtime(true) - $startedAt;

    $frames = sseFrames($body);
    $last = end($frames);

    expect(array_column($frames, 'id'))->toBe(['1', '2', '3'])
        ->and($last['event'])->toBe('done')
        ->and($elapsed)->toBeLessThan(AssistantSseStreamResponder::MAX_HOLD_SECONDS);

    $payload = json_decode($last['data'], true);

    expect($payload)->toHaveKeys([
        'message_ulid', 'status', 'content', 'finish_reason', 'error_code',
        'tokens_in', 'tokens_out', 'tokens_estimated', 'last_seq', 'finished',
    ])
        ->and($payload['message_ulid'])->toBe($ulid)
        ->and($payload['status'])->toBe(AssistantMessage::STATUS_DONE)
        ->and($payload['content'])->toBe('Jawaban')
        ->and($payload['last_seq'])->toBe(3)
        ->and($payload['finished'])->toBeTrue();
});

test('pesan failed dan cancelled juga mengirim done terminal', function (string $status) {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, $status);
    Sanctum::actingAs($owner);

    $body = $this->withHeaders(['Accept' => 'text/event-stream'])
        ->get('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream')
        ->streamedContent();

    $frames = sseFrames($body);

    expect(end($frames)['event'])->toBe('done')
        ->and(json_decode(end($frames)['data'], true)['status'])->toBe($status);
})->with([
    AssistantMessage::STATUS_FAILED,
    AssistantMessage::STATUS_CANCELLED,
]);

test('pesan non-terminal mengirim retry dan reconnect dalam batas hold', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $ulid = (string) $turn['assistant_message']->ulid;
    app(AssistantTurnStreamBuffer::class)->append($ulid, 'started', []);
    Sanctum::actingAs($owner);

    $startedAt = microtime(true);
    $body = $this->withHeaders(['Accept' => 'text/event-stream'])
        ->get('/api/assistant/messages/' . $ulid . '/stream')
        ->streamedContent();
    $elapsed = microtime(true) - $startedAt;

    $frames = sseFrames($body);
    $last = end($frames);
    $payload = json_decode($last['data'], true);

    expect($body)->toContain("retry: 500\n")
        ->and($last['event'])->toBe('reconnect')
        ->and($payload['last_seq'])->toBe(1)
        ->and($payload['finished'])->toBeFalse()
        ->and($payload['status'])->toBe(AssistantMessage::STATUS_RUNNING)
        ->and($elapsed)->toBeLessThanOrEqual(AssistantSseStreamResponder::MAX_HOLD_SECONDS + 1);
});

test('hard clamp: sse_max_hold_seconds 60 tetap dibatasi 3 detik dan poll 5000ms menjadi 1000ms', function () {
    config(['assistant.sse_max_hold_seconds' => 60, 'assistant.sse_poll_interval_ms' => 5000]);

    $responder = app(AssistantSseStreamResponder::class);

    expect($responder->clampedMaxHoldSeconds())->toBe(3)
        ->and($responder->clampedPollIntervalMs())->toBe(1000);
});

test('hard clamp: nilai rendah dinaikkan ke minimum 1 detik dan 50 ms', function () {
    config(['assistant.sse_max_hold_seconds' => 0, 'assistant.sse_poll_interval_ms' => 1]);

    $responder = app(AssistantSseStreamResponder::class);

    expect($responder->clampedMaxHoldSeconds())->toBe(1)
        ->and($responder->clampedPollIntervalMs())->toBe(50);
});

// ---------------------------------------------------------------------------
// Sanitasi & otorisasi
// ---------------------------------------------------------------------------

test('nama event dengan CRLF disanitasi dan tidak memecah frame SSE', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    app(AssistantTurnStreamBuffer::class)->append($ulid, "tool\r\nevil: injected", ['ok' => true]);
    Sanctum::actingAs($owner);

    $body = $this->withHeaders(['Accept' => 'text/event-stream'])
        ->get('/api/assistant/messages/' . $ulid . '/stream')
        ->streamedContent();

    $frames = sseFrames($body);

    expect($frames[0]['event'])->toBe('toolevilinjected')
        ->and($body)->not->toContain("\revil:")
        ->and(array_key_exists('evil', $frames[0]))->toBeFalse();
});

test('nama event kosong setelah sanitasi memakai fallback message', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    app(AssistantTurnStreamBuffer::class)->append($ulid, '!!!', []);
    Sanctum::actingAs($owner);

    $body = $this->withHeaders(['Accept' => 'text/event-stream'])
        ->get('/api/assistant/messages/' . $ulid . '/stream')
        ->streamedContent();

    expect(sseFrames($body)[0]['event'])->toBe('message');
});

test('otorisasi SSE identik dengan JSON: user lain 403, tanpa assistant.use 403, anonim 401', function () {
    $owner = sseAssistantUser();
    $other = sseAssistantUser();
    $noPermission = sseAssistantUser([]);
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $path = '/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream';

    Sanctum::actingAs($other);
    $this->withHeaders(['Accept' => 'text/event-stream'])->getJson($path)->assertForbidden();
    $this->get($path . '?transport=sse')->assertForbidden();

    Sanctum::actingAs($noPermission);
    $this->withHeaders(['Accept' => 'text/event-stream'])->getJson($path)->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->withHeaders(['Accept' => 'text/event-stream'])->getJson($path)->assertUnauthorized();
});

test('SSE pada pesan milik user lain tidak membocorkan event', function () {
    $owner = sseAssistantUser();
    $other = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    app(AssistantTurnStreamBuffer::class)->append($ulid, 'delta', ['text' => 'rahasia']);

    Sanctum::actingAs($other);
    $response = $this->withHeaders(['Accept' => 'text/event-stream'])
        ->get('/api/assistant/messages/' . $ulid . '/stream');

    $response->assertForbidden();
    expect($response->getContent())->not->toContain('rahasia');
});

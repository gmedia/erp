<?php

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Employee;
use App\Models\Permission;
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

/**
 * Daftar `id:` dari frame yang memilikinya.
 *
 * @return list<string>
 */
function sseFrameIds(string $body): array
{
    return array_values(array_filter(array_column(sseFrames($body), 'id')));
}

// ---------------------------------------------------------------------------
// Opt-in & negosiasi transport
// ---------------------------------------------------------------------------

test('default config sse_enabled adalah false tanpa mutasi beforeEach', function () {
    $file = require base_path('config/assistant.php');

    expect($file['sse_enabled'])->toBeFalse()
        ->and($file['sse_max_hold_seconds'])->toBe(3);
});

test('default sse_enabled false: Accept text/event-stream dan transport=sse tetap JSON polling', function () {
    config(['assistant.sse_enabled' => false]);

    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $ulid = (string) $turn['assistant_message']->ulid;
    Sanctum::actingAs($owner);

    $this->get('/api/assistant/messages/' . $ulid . '/stream', ['Accept' => 'text/event-stream'])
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
        ->assertJsonStructure(['enabled', 'mode', 'supports_tools', 'quota', 'suggested_prompts', 'queued_overdue_count']);

    config(['assistant.sse_enabled' => true]);
    $this->getJson('/api/assistant/status')
        ->assertOk()
        ->assertJsonPath('sse_enabled', true);
});

test('sse_enabled true: Accept application/json tetap JSON polling', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->get('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream', ['Accept' => 'application/json'])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('finished', false);
});

test('sse_enabled true: transport=json dengan Accept text/event-stream tetap JSON polling', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->get('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream?transport=json', ['Accept' => 'text/event-stream'])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('finished', false);
});

test('Accept */* tidak memicu SSE', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->get('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream', ['Accept' => '*/*'])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json');
});

test('negosiasi Accept sesuai RFC 9110', function (string $accept, string $expectedContentType) {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    Sanctum::actingAs($owner);

    $this->get('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream', ['Accept' => $accept])
        ->assertOk()
        ->assertHeader('Content-Type', $expectedContentType);
})->with([
    'q=0 pada text/event-stream menolak SSE' => ['text/event-stream;q=0', 'application/json'],
    'q=0 pada event-stream dengan json lain menolak SSE' => ['application/json, text/event-stream;q=0', 'application/json'],
    'media type case-insensitive memilih SSE' => ['TEXT/EVENT-STREAM', 'text/event-stream; charset=UTF-8'],
    'q positif di atas nol memilih SSE' => ['application/json, text/event-stream;q=0.5', 'text/event-stream; charset=UTF-8'],
    'media type mirip tapi berbeda menolak SSE' => ['text/event-stream-custom', 'application/json'],
]);

test('transport tidak valid ditolak 422', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->getJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream?transport=websocket')
        ->assertUnprocessable();
});

test('query array after dan transport ditolak 422, termasuk dengan Accept text/event-stream', function (string $query) {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    Sanctum::actingAs($owner);

    $path = '/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream?' . $query;

    $this->getJson($path)->assertUnprocessable();
    $this->get($path, ['Accept' => 'text/event-stream'])->assertUnprocessable();
})->with([
    'after array' => ['after[]=1'],
    'transport array' => ['transport[]=sse'],
]);

// ---------------------------------------------------------------------------
// Header & replay
// ---------------------------------------------------------------------------

test('sse_enabled true + Accept text/event-stream: header SSE lengkap', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    Sanctum::actingAs($owner);

    $response = $this->get('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream', ['Accept' => 'text/event-stream']);

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8')
        ->assertHeader('X-Accel-Buffering', 'no');

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    $response->streamedContent();
});

test('?transport=sse memilih SSE dengan header yang sama dan menghasilkan frame', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    app(AssistantTurnStreamBuffer::class)->append($ulid, 'delta', ['text' => 'Halo']);
    Sanctum::actingAs($owner);

    $response = $this->get('/api/assistant/messages/' . $ulid . '/stream?transport=sse');

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8')
        ->assertHeader('X-Accel-Buffering', 'no');

    $frames = sseFrames($response->streamedContent());

    expect(array_column($frames, 'event'))->toBe(['delta', 'done']);
});

test('replay event berurutan setelah ?after= dan Last-Event-ID, mengabaikan Last-Event-ID tidak valid', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    $buffer = app(AssistantTurnStreamBuffer::class);

    $buffer->append($ulid, 'started', ['message_ulid' => $ulid]);
    $buffer->append($ulid, 'tool', ['tool' => 'asset_lookup', 'status' => 'ok']);
    $buffer->append($ulid, 'delta', ['text' => 'Halo']);
    $buffer->append($ulid, 'delta', ['text' => 'Dunia']);
    Sanctum::actingAs($owner);

    // Last-Event-ID (2) lebih besar dari ?after=1 -> replay mulai seq 3.
    $body = $this->get('/api/assistant/messages/' . $ulid . '/stream?after=1', ['Accept' => 'text/event-stream', 'Last-Event-ID' => '2'])
        ->streamedContent();

    // Buffer berisi seq 1..4; frame done otoritatif membawa id = last_seq (4).
    expect(sseFrameIds($body))->toBe(['3', '4', '4']);

    // Header tidak valid diabaikan tanpa HTTP 500.
    $invalid = $this->get('/api/assistant/messages/' . $ulid . '/stream?after=2', ['Accept' => 'text/event-stream', 'Last-Event-ID' => 'invalid-abc'])
        ->streamedContent();

    expect(sseFrameIds($invalid))->toBe(['3', '4', '4']);
});

test('Last-Event-ID negatif atau kosong tidak menurunkan after', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    $buffer = app(AssistantTurnStreamBuffer::class);

    $buffer->append($ulid, 'started', []);
    $buffer->append($ulid, 'delta', ['text' => 'A']);
    Sanctum::actingAs($owner);

    foreach (['-1', ''] as $lastEventId) {
        $body = $this->get('/api/assistant/messages/' . $ulid . '/stream?after=1', ['Accept' => 'text/event-stream', 'Last-Event-ID' => $lastEventId])
            ->streamedContent();

        // Buffer berisi seq 1..2; after=1 -> seq 2, lalu done otoritatif id 2.
        expect(sseFrameIds($body))->toBe(['2', '2']);
    }
});

test('Last-Event-ID melebihi PHP_INT_MAX diabaikan dan tetap menerima semua event sejak seq 1', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    $buffer = app(AssistantTurnStreamBuffer::class);

    $buffer->append($ulid, 'started', []);
    $buffer->append($ulid, 'delta', ['text' => 'A']);
    Sanctum::actingAs($owner);

    $body = $this->get('/api/assistant/messages/' . $ulid . '/stream', ['Accept' => 'text/event-stream', 'Last-Event-ID' => '999999999999999999999999999999'])
        ->streamedContent();

    // Buffer berisi seq 1..2; PHP_INT_MAX+ diabaikan, replay seq 1 dan 2, done id 2.
    expect(sseFrameIds($body))->toBe(['1', '2', '2']);
});

// ---------------------------------------------------------------------------
// Terminal & hold
// ---------------------------------------------------------------------------

test('pesan terminal menguras sisa event lalu mengirim tepat satu done lengkap tanpa menunggu hold', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    $buffer = app(AssistantTurnStreamBuffer::class);

    $buffer->append($ulid, 'started', []);
    $buffer->append($ulid, 'delta', ['text' => 'Jawaban']);
    $buffer->append($ulid, 'done', ['finish_reason' => 'stop']);
    Sanctum::actingAs($owner);

    $startedAt = microtime(true);
    $body = $this->get('/api/assistant/messages/' . $ulid . '/stream', ['Accept' => 'text/event-stream'])
        ->streamedContent();
    $elapsed = microtime(true) - $startedAt;

    $frames = sseFrames($body);
    $doneFrames = array_values(array_filter($frames, fn (array $frame): bool => ($frame['event'] ?? null) === 'done'));
    $last = end($frames);

    // Event buffer done (seq 3) dilewati; hanya frame done otoritatif yang membawa id 3.
    expect(array_column($frames, 'id'))->toBe(['1', '2', '3'])
        ->and($doneFrames)->toHaveCount(1)
        ->and($last['event'])->toBe('done')
        ->and($last['id'])->toBe('3')
        ->and($elapsed)->toBeLessThan(AssistantSseStreamResponder::MAX_HOLD_SECONDS);

    $payload = json_decode($last['data'], true);
    $persisted = $turn['assistant_message']->fresh();

    expect($payload)->toBe([
        'message_ulid' => $ulid,
        'status' => AssistantMessage::STATUS_DONE,
        'content' => $persisted->content,
        'finish_reason' => $persisted->finish_reason,
        'error_code' => $persisted->error_code,
        'tokens_in' => $persisted->tokens_in,
        'tokens_out' => $persisted->tokens_out,
        'tokens_estimated' => $persisted->tokens_estimated,
        'last_seq' => 3,
        'finished' => true,
    ]);
});

test('pesan failed dan cancelled juga mengirim done terminal', function (string $status) {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, $status);
    Sanctum::actingAs($owner);

    $body = $this->get('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream', ['Accept' => 'text/event-stream'])
        ->streamedContent();

    $frames = sseFrames($body);

    expect(end($frames)['event'])->toBe('done')
        ->and(json_decode(end($frames)['data'], true)['status'])->toBe($status);
})->with([
    AssistantMessage::STATUS_FAILED,
    AssistantMessage::STATUS_CANCELLED,
]);

test('baris pesan terhapus mengirim satu done cancelled dengan skema penuh', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $ulid = (string) $turn['assistant_message']->ulid;
    app(AssistantTurnStreamBuffer::class)->append($ulid, 'started', []);

    // Route binding menolak baris yang sudah hilang, jadi jalur $current === null diuji
    // langsung pada responder dengan model yang sudah tidak ada di database.
    $message = $turn['assistant_message'];
    AssistantMessage::query()->whereKey($message->getKey())->delete();

    $response = app(AssistantSseStreamResponder::class)->respond($message, 0);

    // Responder memanggil ob_flush() pada buffer terluar; buffer luar menampung output.
    ob_start();
    ob_start();
    $response->sendContent();
    $inner = (string) ob_get_clean();
    $body = $inner . (string) ob_get_clean();

    $doneFrames = array_values(array_filter(
        sseFrames($body),
        fn (array $frame): bool => ($frame['event'] ?? null) === 'done',
    ));

    expect($doneFrames)->toHaveCount(1);

    $payload = json_decode($doneFrames[0]['data'], true);

    expect($payload)->toBe([
        'message_ulid' => $ulid,
        'status' => AssistantMessage::STATUS_CANCELLED,
        'content' => null,
        'finish_reason' => 'cancelled',
        'error_code' => null,
        'tokens_in' => 0,
        'tokens_out' => 0,
        'tokens_estimated' => false,
        'last_seq' => 1,
        'finished' => true,
    ])->and($doneFrames[0]['id'])->toBe('1');
});

test('pesan non-terminal mengirim retry dan reconnect dalam batas hold', function () {
    config(['assistant.sse_max_hold_seconds' => 1]);

    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $ulid = (string) $turn['assistant_message']->ulid;
    app(AssistantTurnStreamBuffer::class)->append($ulid, 'started', []);
    Sanctum::actingAs($owner);

    $startedAt = microtime(true);
    $body = $this->get('/api/assistant/messages/' . $ulid . '/stream', ['Accept' => 'text/event-stream'])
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

test('hard clamp: sse_max_hold_seconds negatif -5 dinaikkan ke 1 detik', function () {
    config(['assistant.sse_max_hold_seconds' => -5]);

    expect(app(AssistantSseStreamResponder::class)->clampedMaxHoldSeconds())->toBe(1);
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

    $body = $this->get('/api/assistant/messages/' . $ulid . '/stream', ['Accept' => 'text/event-stream'])
        ->streamedContent();

    $frames = sseFrames($body);

    expect($frames[0]['event'])->toBe('toolevilinjected')
        ->and($body)->not->toContain("\nevil:")
        ->and($body)->not->toContain("\r")
        ->and(array_key_exists('evil', $frames[0]))->toBeFalse();
});

test('nama event kosong setelah sanitasi memakai fallback message', function () {
    $owner = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    app(AssistantTurnStreamBuffer::class)->append($ulid, '!!!', []);
    Sanctum::actingAs($owner);

    $body = $this->get('/api/assistant/messages/' . $ulid . '/stream', ['Accept' => 'text/event-stream'])
        ->streamedContent();

    expect(sseFrames($body)[0]['event'])->toBe('message');
});

test('ULID tidak ada menghasilkan 404 untuk Accept text/event-stream dan transport=sse', function () {
    $owner = sseAssistantUser();
    Sanctum::actingAs($owner);

    $missing = '01HZZZZZZZZZZZZZZZZZZZZZZZ';

    $this->get('/api/assistant/messages/' . $missing . '/stream', ['Accept' => 'text/event-stream'])
        ->assertNotFound();
    $this->get('/api/assistant/messages/' . $missing . '/stream?transport=sse')
        ->assertNotFound();
});

test('otorisasi SSE identik dengan JSON: user lain 403, tanpa assistant.use 403, anonim 401', function () {
    $owner = sseAssistantUser();
    $other = sseAssistantUser();
    $noPermission = sseAssistantUser([]);
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $path = '/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream';

    Sanctum::actingAs($other);
    $this->get($path, ['Accept' => 'text/event-stream'])->assertForbidden();
    $this->get($path . '?transport=sse')->assertForbidden();

    Sanctum::actingAs($noPermission);
    $this->get($path, ['Accept' => 'text/event-stream'])->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->get($path, ['Accept' => 'text/event-stream'])->assertUnauthorized();
});

test('SSE pada pesan milik user lain tidak membocorkan event', function () {
    $owner = sseAssistantUser();
    $other = sseAssistantUser();
    $turn = sseAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    $ulid = (string) $turn['assistant_message']->ulid;
    app(AssistantTurnStreamBuffer::class)->append($ulid, 'delta', ['text' => 'rahasia']);

    Sanctum::actingAs($other);
    $response = $this->get('/api/assistant/messages/' . $ulid . '/stream', ['Accept' => 'text/event-stream']);

    $response->assertForbidden();
    expect($response->getContent())->not->toContain('rahasia');
});

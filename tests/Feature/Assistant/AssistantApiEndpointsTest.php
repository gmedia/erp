<?php

use App\Assistant\AssistantSettings;
use App\Jobs\Assistant\RunAssistantTurnJob;
use App\Models\AssistantConversation;
use App\Models\AssistantFeedback;
use App\Models\AssistantMessage;
use App\Models\AssistantToolCall;
use App\Models\AssistantUsageDaily;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\AssistantTurnStreamBuffer;
use App\Services\Assistant\Guard\AssistantTurnLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('assistant');

beforeEach(function () {
    Cache::flush();
    config(['assistant.lock_store' => '']);
});

/**
 * Simpan satu setting Asisten untuk test ini saja.
 */
function apiAssistantSetting(string $key, mixed $value, string $type = 'string'): void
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
function apiAssistantUser(array $permissions = ['assistant.use']): User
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
 * Percakapan + pesan user (done) + pesan asisten (status sesuai argumen).
 *
 * @return array{conversation: AssistantConversation, user_message: AssistantMessage, assistant_message: AssistantMessage}
 */
function apiAssistantTurn(User $owner, string $assistantStatus = AssistantMessage::STATUS_DONE): array
{
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id, 'title' => 'Judul']);

    $userMessage = AssistantMessage::factory()->create([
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
        'finish_reason' => $assistantStatus === AssistantMessage::STATUS_DONE ? 'stop' : null,
        'tokens_in' => 12,
        'tokens_out' => 7,
    ]);

    return [
        'conversation' => $conversation,
        'user_message' => $userMessage,
        'assistant_message' => $assistantMessage,
    ];
}

/**
 * Siapkan mode LLM aktif agar POST /messages lolos guard.
 */
function apiAssistantEnableLlm(): void
{
    apiAssistantSetting('assistant_enabled', true, 'boolean');
    apiAssistantSetting('assistant_mode', AssistantSettings::MODE_LLM);
    apiAssistantSetting('assistant_daily_budget_units', 100000);
}

// ---------------------------------------------------------------------------
// Izin & ULID ketat
// ---------------------------------------------------------------------------

test('izin: tanpa assistant.use semua endpoint pengguna ditolak 403', function () {
    $user = apiAssistantUser([]);
    Sanctum::actingAs($user);

    $this->getJson('/api/assistant/status')->assertForbidden();
    $this->getJson('/api/assistant/guides/search?q=aset')->assertForbidden();
    $this->getJson('/api/assistant/conversations')->assertForbidden();
    $this->postJson('/api/assistant/conversations')->assertForbidden();
});

test('izin: admin/usage ditolak 403 tanpa assistant.admin', function () {
    $user = apiAssistantUser(['assistant.use']);
    Sanctum::actingAs($user);

    $this->getJson('/api/assistant/admin/usage')->assertForbidden();
});

test('izin: assistant.admin tetap 403 saat membuka percakapan milik user lain', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $admin = apiAssistantUser(['assistant.use', 'assistant.admin']);
    $turn = apiAssistantTurn($owner);

    Sanctum::actingAs($admin);

    $this->getJson('/api/assistant/conversations/' . $turn['conversation']->ulid)->assertForbidden();
    $this->deleteJson('/api/assistant/conversations/' . $turn['conversation']->ulid)->assertForbidden();
    $this->postJson('/api/assistant/conversations/' . $turn['conversation']->ulid . '/messages', ['content' => 'halo'])->assertForbidden();
    $this->getJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream')->assertForbidden();
    $this->postJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/cancel')->assertForbidden();
    $this->postJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/feedback', ['rating' => 1])->assertForbidden();
});

test('izin: user lain (tanpa admin) ditolak 403 untuk percakapan dan pesan milik user A', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $other = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner);

    Sanctum::actingAs($other);

    $this->getJson('/api/assistant/conversations/' . $turn['conversation']->ulid)->assertForbidden();
    $this->getJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream')->assertForbidden();
    $this->postJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/feedback', ['rating' => -1])->assertForbidden();
});

test('ulid ketat: id numerik percakapan ditolak 404 meski numeric_route_fallback aktif', function () {
    config(['ulid.numeric_route_fallback' => true]);

    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner);
    Sanctum::actingAs($owner);

    $this->getJson('/api/assistant/conversations/' . $turn['conversation']->id)->assertNotFound();
});

test('ulid ketat: id numerik pesan pada stream ditolak 404 meski numeric_route_fallback aktif', function () {
    config(['ulid.numeric_route_fallback' => true]);

    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner);
    Sanctum::actingAs($owner);

    $this->getJson('/api/assistant/messages/' . $turn['assistant_message']->id . '/stream')->assertNotFound();
});

test('route stream memakai throttle assistant-stream dan mengecualikan throttle api', function () {
    $found = collect(app('router')->getRoutes()->getRoutes())
        ->first(fn ($route) => $route->uri() === 'api/assistant/messages/{message}/stream');

    expect($found)->not->toBeNull();

    $middleware = $found->gatherMiddleware();

    expect($middleware)->toContain('throttle:assistant-stream')
        ->and($middleware)->not->toContain('throttle:api')
        ->and($middleware)->not->toContain('throttle:assistant');
});

// ---------------------------------------------------------------------------
// Status, guide, percakapan
// ---------------------------------------------------------------------------

test('GET status mengembalikan mode, kuota, dan saran pertanyaan', function () {
    apiAssistantEnableLlm();
    $user = apiAssistantUser(['assistant.use']);
    Sanctum::actingAs($user);

    $this->getJson('/api/assistant/status')
        ->assertOk()
        ->assertJsonPath('enabled', true)
        ->assertJsonPath('mode', AssistantSettings::MODE_LLM)
        ->assertJsonStructure(['quota' => ['daily_budget_units', 'used_today', 'remaining', 'exceeded', 'installation_used_today'], 'suggested_prompts', 'queued_overdue_count']);
});

test('GET guides/search mengembalikan query dan hasil dengan bentuk source/anchor/heading/snippet/url', function () {
    $user = apiAssistantUser(['assistant.use']);
    Sanctum::actingAs($user);

    $response = $this->getJson('/api/assistant/guides/search?q=' . urlencode('cara membuat purchase order') . '&limit=3')
        ->assertOk()
        ->assertJsonPath('query', 'cara membuat purchase order')
        ->assertJsonStructure(['query', 'results']);

    foreach ($response->json('results') as $hit) {
        expect($hit)->toHaveKeys(['source', 'anchor', 'heading', 'snippet', 'url'])
            ->and($hit['url'])->toStartWith('/user-guide');
    }

    expect(count($response->json('results')))->toBeLessThanOrEqual(3);
});

test('guides/search menolak q kosong dan limit di luar 1..10', function () {
    $user = apiAssistantUser(['assistant.use']);
    Sanctum::actingAs($user);

    $this->getJson('/api/assistant/guides/search')->assertUnprocessable();
    $this->getJson('/api/assistant/guides/search?q=aset&limit=0')->assertUnprocessable();
    $this->getJson('/api/assistant/guides/search?q=aset&limit=11')->assertUnprocessable();
});

test('GET conversations hanya mengembalikan percakapan milik pengguna sendiri', function () {
    $user = apiAssistantUser(['assistant.use']);
    $other = apiAssistantUser(['assistant.use']);
    $mine = AssistantConversation::factory()->create(['user_id' => $user->id]);
    AssistantConversation::factory()->create(['user_id' => $other->id]);

    Sanctum::actingAs($user);

    $response = $this->getJson('/api/assistant/conversations')->assertOk();

    expect(collect($response->json('data'))->pluck('ulid')->all())->toBe([$mine->ulid]);
});

test('POST conversations membuat percakapan baru milik pengguna', function () {
    $user = apiAssistantUser(['assistant.use']);
    Sanctum::actingAs($user);

    $this->postJson('/api/assistant/conversations', ['page_context' => ['route' => 'assets']])
        ->assertCreated()
        ->assertJsonPath('title', null);

    $conversation = AssistantConversation::query()->where('user_id', $user->id)->firstOrFail();
    expect($conversation->page_context)->toBe(['route' => 'assets']);
});

test('GET conversations/{ulid} menampilkan percakapan dan pesannya untuk pemilik', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner);
    Sanctum::actingAs($owner);

    $this->getJson('/api/assistant/conversations/' . $turn['conversation']->ulid)
        ->assertOk()
        ->assertJsonPath('conversation.ulid', $turn['conversation']->ulid)
        ->assertJsonCount(2, 'messages');
});

test('DELETE conversations mem-purge content, feedback.comment, dan tool_calls.arguments lalu soft-delete', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner);

    AssistantFeedback::query()->create([
        'message_id' => $turn['assistant_message']->id,
        'user_id' => $owner->id,
        'rating' => -1,
        'comment' => 'Komentar rahasia',
    ]);

    AssistantToolCall::query()->create([
        'message_id' => $turn['assistant_message']->id,
        'tool' => 'asset_lookup',
        'arguments' => ['keyword' => 'rahasia'],
        'status' => 'ok',
        'row_count' => 1,
        'duration_ms' => 5,
    ]);

    Sanctum::actingAs($owner);

    $this->deleteJson('/api/assistant/conversations/' . $turn['conversation']->ulid)->assertNoContent();

    expect(AssistantConversation::withTrashed()->find($turn['conversation']->id)->trashed())->toBeTrue()
        ->and(AssistantConversation::withTrashed()->find($turn['conversation']->id)->content_purged_at)->not->toBeNull()
        ->and(AssistantMessage::query()->where('conversation_id', $turn['conversation']->id)->whereNotNull('content')->count())->toBe(0)
        ->and(DB::table('assistant_feedback')->where('message_id', $turn['assistant_message']->id)->value('comment'))->toBeNull()
        ->and(DB::table('assistant_tool_calls')->where('message_id', $turn['assistant_message']->id)->value('arguments'))->toBeNull();
});

test('DELETE conversations ditolak 403 untuk pengguna lain walau punya assistant.admin', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $admin = apiAssistantUser(['assistant.use', 'assistant.admin']);
    $turn = apiAssistantTurn($owner);

    Sanctum::actingAs($admin);

    $this->deleteJson('/api/assistant/conversations/' . $turn['conversation']->ulid)->assertForbidden();

    expect(AssistantConversation::query()->find($turn['conversation']->id))->not->toBeNull()
        ->and(AssistantMessage::query()->where('conversation_id', $turn['conversation']->id)->whereNotNull('content')->count())->toBe(2);
});

// ---------------------------------------------------------------------------
// POST /messages
// ---------------------------------------------------------------------------

test('POST messages menerima pesan: 202, dispatch job, dan judul dari 80 karakter pertama', function () {
    Queue::fake();
    apiAssistantEnableLlm();

    $owner = apiAssistantUser(['assistant.use']);
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id, 'title' => null]);
    Sanctum::actingAs($owner);

    $content = str_repeat('a', 120);

    $response = $this->postJson('/api/assistant/conversations/' . $conversation->ulid . '/messages', ['content' => $content])
        ->assertStatus(202)
        ->assertJsonStructure(['message_ulid', 'conversation_ulid', 'user_message', 'assistant_message']);

    Queue::assertPushed(RunAssistantTurnJob::class);

    $conversation->refresh();
    expect($conversation->title)->toHaveLength(80)
        ->and($conversation->last_message_at)->not->toBeNull()
        ->and($response->json('conversation_ulid'))->toBe($conversation->ulid)
        ->and($response->json('assistant_message.status'))->toBe(AssistantMessage::STATUS_QUEUED);
});

test('POST messages menolak content kosong setelah trim dan melebihi 4000 karakter (422)', function () {
    apiAssistantEnableLlm();
    $owner = apiAssistantUser(['assistant.use']);
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    Sanctum::actingAs($owner);

    $this->postJson('/api/assistant/conversations/' . $conversation->ulid . '/messages', ['content' => '   '])->assertUnprocessable();
    $this->postJson('/api/assistant/conversations/' . $conversation->ulid . '/messages', ['content' => str_repeat('x', 4001)])->assertUnprocessable();
});

test('POST messages mengembalikan 422 assistant.llm_unavailable saat mode bukan llm', function () {
    apiAssistantSetting('assistant_enabled', true, 'boolean');
    apiAssistantSetting('assistant_mode', AssistantSettings::MODE_GUIDE_ONLY);

    $owner = apiAssistantUser(['assistant.use']);
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    Sanctum::actingAs($owner);

    $this->postJson('/api/assistant/conversations/' . $conversation->ulid . '/messages', ['content' => 'halo'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'assistant.llm_unavailable');
});

test('POST messages mengembalikan 429 assistant.turn_in_progress saat lock pengguna aktif', function () {
    Queue::fake();
    apiAssistantEnableLlm();

    $owner = apiAssistantUser(['assistant.use']);
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    app(AssistantTurnLock::class)->acquireForUser($owner->id, 'pemegang-lain', 180);

    Sanctum::actingAs($owner);

    $this->postJson('/api/assistant/conversations/' . $conversation->ulid . '/messages', ['content' => 'halo'])
        ->assertStatus(429)
        ->assertJsonPath('error_code', 'assistant.turn_in_progress');

    Queue::assertNothingPushed();
});

test('POST messages mengembalikan 429 assistant.quota_exceeded saat kuota harian habis', function () {
    Queue::fake();
    apiAssistantEnableLlm();
    apiAssistantSetting('assistant_daily_budget_units', 10);

    $owner = apiAssistantUser(['assistant.use']);
    AssistantUsageDaily::query()->create([
        'user_id' => $owner->id,
        'date' => now()->toDateString(),
        'requests' => 1,
        'tokens_in' => 8,
        'tokens_out' => 8,
    ]);

    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    Sanctum::actingAs($owner);

    $this->postJson('/api/assistant/conversations/' . $conversation->ulid . '/messages', ['content' => 'halo'])
        ->assertStatus(429)
        ->assertJsonPath('error_code', 'assistant.quota_exceeded');

    Queue::assertNothingPushed();
});

test('POST messages melepas lock pengguna bila slot instalasi penuh (installation_busy)', function () {
    Queue::fake();
    apiAssistantEnableLlm();
    // Minimum slot instalasi adalah 4 (AssistantTurnLock::maxSlotScan); isi seluruhnya.
    $lock = app(AssistantTurnLock::class);

    for ($i = 0; $i < 4; $i++) {
        $lock->acquireInstallationSlot('slot-penuh-' . $i, 4, 180);
    }

    $owner = apiAssistantUser(['assistant.use']);
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    Sanctum::actingAs($owner);

    $this->postJson('/api/assistant/conversations/' . $conversation->ulid . '/messages', ['content' => 'halo'])
        ->assertStatus(429)
        ->assertJsonPath('error_code', 'assistant.installation_busy');

    expect($lock->isUserBusy($owner->id))->toBeFalse();
    Queue::assertNothingPushed();
});

test('POST messages menolak pengiriman ke percakapan milik user lain (403)', function () {
    Queue::fake();
    apiAssistantEnableLlm();

    $owner = apiAssistantUser(['assistant.use']);
    $other = apiAssistantUser(['assistant.use']);
    $conversation = AssistantConversation::factory()->create(['user_id' => $owner->id]);
    Sanctum::actingAs($other);

    $this->postJson('/api/assistant/conversations/' . $conversation->ulid . '/messages', ['content' => 'halo'])->assertForbidden();
    Queue::assertNothingPushed();
});

// ---------------------------------------------------------------------------
// GET stream
// ---------------------------------------------------------------------------

test('GET stream mengembalikan event sesuai after dengan header Cache-Control dan Retry-After saat belum selesai', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    $buffer = app(AssistantTurnStreamBuffer::class);
    $ulid = (string) $turn['assistant_message']->ulid;

    $buffer->append($ulid, 'started', ['message_ulid' => $ulid]);
    $buffer->append($ulid, 'tool', ['tool' => 'asset_lookup', 'status' => 'ok']);
    $buffer->append($ulid, 'done', ['finish_reason' => 'stop']);

    Sanctum::actingAs($owner);

    $response = $this->getJson('/api/assistant/messages/' . $ulid . '/stream?after=1')
        ->assertOk()
        ->assertHeader('Retry-After', '1')
        ->assertJsonPath('finished', false)
        ->assertJsonPath('last_seq', 3)
        ->assertJsonCount(2, 'events');

    expect(collect($response->json('events'))->pluck('seq')->all())->toBe([2, 3])
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

test('GET stream menandai finished dan tanpa Retry-After ketika pesan sudah done', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    Sanctum::actingAs($owner);

    $response = $this->getJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream')
        ->assertOk()
        ->assertJsonPath('finished', true)
        ->assertJsonPath('status', AssistantMessage::STATUS_DONE);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->has('Retry-After'))->toBeFalse();
});

test('GET stream menolak after negatif (422)', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->getJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/stream?after=-1')->assertUnprocessable();
});

// ---------------------------------------------------------------------------
// POST cancel
// ---------------------------------------------------------------------------

test('POST cancel membatalkan pesan queued langsung dan menambah event cancelled', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner, AssistantMessage::STATUS_QUEUED);
    Sanctum::actingAs($owner);

    $this->postJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/cancel')
        ->assertOk()
        ->assertJsonPath('status', AssistantMessage::STATUS_CANCELLED);

    expect($turn['assistant_message']->fresh()->status)->toBe(AssistantMessage::STATUS_CANCELLED)
        ->and($turn['assistant_message']->fresh()->finish_reason)->toBe('cancelled');

    $events = app(AssistantTurnStreamBuffer::class)->since((string) $turn['assistant_message']->ulid);
    expect(collect($events)->pluck('type')->all())->toContain('cancelled');
});

test('POST cancel pada pesan running menyetel flag cancel dan membalas 202 cancelling', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner, AssistantMessage::STATUS_RUNNING);
    Sanctum::actingAs($owner);

    $this->postJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/cancel')
        ->assertStatus(202)
        ->assertJsonPath('status', 'cancelling');

    expect(app(AssistantTurnLock::class)->isCancelled((string) $turn['assistant_message']->ulid))->toBeTrue()
        ->and($turn['assistant_message']->fresh()->status)->toBe(AssistantMessage::STATUS_RUNNING);
});

test('POST cancel idempoten untuk pesan yang sudah terminal', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner, AssistantMessage::STATUS_DONE);
    Sanctum::actingAs($owner);

    $this->postJson('/api/assistant/messages/' . $turn['assistant_message']->ulid . '/cancel')
        ->assertOk()
        ->assertJsonPath('status', AssistantMessage::STATUS_DONE);

    expect($turn['assistant_message']->fresh()->status)->toBe(AssistantMessage::STATUS_DONE);
});

// ---------------------------------------------------------------------------
// POST feedback
// ---------------------------------------------------------------------------

test('POST feedback membuat lalu memperbarui penilaian secara idempoten', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner);
    Sanctum::actingAs($owner);
    $url = '/api/assistant/messages/' . $turn['assistant_message']->ulid . '/feedback';

    $this->postJson($url, ['rating' => 1, 'comment' => 'Bagus'])->assertOk();
    $this->postJson($url, ['rating' => -1, 'comment' => 'Kurang tepat'])->assertOk();

    expect(AssistantFeedback::query()->where('message_id', $turn['assistant_message']->id)->where('user_id', $owner->id)->count())->toBe(1)
        ->and(AssistantFeedback::query()->where('message_id', $turn['assistant_message']->id)->value('rating'))->toBe(-1);
});

test('POST feedback menolak rating selain -1 dan 1 serta komentar > 1000 karakter (422)', function () {
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner);
    Sanctum::actingAs($owner);
    $url = '/api/assistant/messages/' . $turn['assistant_message']->ulid . '/feedback';

    $this->postJson($url, ['rating' => 0])->assertUnprocessable();
    $this->postJson($url, ['rating' => 2])->assertUnprocessable();
    $this->postJson($url, ['comment' => 'tanpa rating'])->assertUnprocessable();
    $this->postJson($url, ['rating' => 1, 'comment' => str_repeat('x', 1001)])->assertUnprocessable();
});

// ---------------------------------------------------------------------------
// GET admin/usage
// ---------------------------------------------------------------------------

test('GET admin/usage mengembalikan metadata dan statistik tool tanpa konten', function () {
    $admin = apiAssistantUser(['assistant.use', 'assistant.admin']);
    $owner = apiAssistantUser(['assistant.use']);
    $turn = apiAssistantTurn($owner);

    AssistantUsageDaily::query()->create([
        'user_id' => $owner->id,
        'date' => now()->toDateString(),
        'requests' => 1,
        'tokens_in' => 12,
        'tokens_out' => 7,
    ]);

    AssistantToolCall::query()->create([
        'message_id' => $turn['assistant_message']->id,
        'tool' => 'asset_lookup',
        'arguments' => ['keyword' => 'rahasia'],
        'status' => 'ok',
        'row_count' => 1,
        'duration_ms' => 9,
    ]);

    Sanctum::actingAs($admin);

    $response = $this->getJson('/api/assistant/admin/usage?days=7')
        ->assertOk()
        ->assertJsonPath('range.days', 7)
        ->assertJsonPath('totals.requests', 1)
        ->assertJsonPath('tools.0.tool', 'asset_lookup')
        ->assertJsonPath('tools.0.ok', 1);

    expect($response->getContent())->not->toContain('Pertanyaan')
        ->and($response->getContent())->not->toContain('rahasia');
});

test('GET admin/usage menolak days di luar 1..90 dan memakai default 30 bila kosong', function () {
    $admin = apiAssistantUser(['assistant.use', 'assistant.admin']);
    Sanctum::actingAs($admin);

    $this->getJson('/api/assistant/admin/usage?days=0')->assertUnprocessable();
    $this->getJson('/api/assistant/admin/usage?days=91')->assertUnprocessable();
    $this->getJson('/api/assistant/admin/usage')->assertOk()->assertJsonPath('range.days', 30);
});

<?php

use App\Models\AssistantConversation;
use App\Models\AssistantFeedback;
use App\Models\AssistantKnowledgeChunk;
use App\Models\AssistantMessage;
use App\Models\AssistantToolCall;
use App\Models\AssistantUsageDaily;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('assistant');

test('conversation dan message otomatis memiliki ulid valid dan route key ulid', function () {
    $conversation = AssistantConversation::factory()->create();
    $message = AssistantMessage::factory()->create(['conversation_id' => $conversation->id]);

    expect($conversation->ulid)->toHaveLength(26)
        ->and(Str::isUlid($conversation->ulid))->toBeTrue()
        ->and($conversation->getRouteKeyName())->toBe('ulid')
        ->and($message->ulid)->toHaveLength(26)
        ->and(Str::isUlid($message->ulid))->toBeTrue()
        ->and($message->getRouteKeyName())->toBe('ulid');
});

test('relasi conversation ke messages, tool calls, dan feedback bekerja', function () {
    $user = User::factory()->create();
    $conversation = AssistantConversation::factory()->create(['user_id' => $user->id]);
    $message = AssistantMessage::factory()
        ->fromAssistant()
        ->done()
        ->create([
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
        ]);

    AssistantToolCall::create([
        'message_id' => $message->id,
        'tool' => 'vehicle_loan.search',
        'arguments' => ['status' => 'approved', 'len' => 5, 'sha256_8' => 'abcd1234'],
        'status' => 'ok',
        'row_count' => 3,
        'duration_ms' => 42,
    ]);
    AssistantFeedback::create([
        'message_id' => $message->id,
        'user_id' => $user->id,
        'rating' => 1,
        'comment' => null,
    ]);

    $conversation->refresh();

    expect($conversation->user->is($user))->toBeTrue()
        ->and($conversation->messages)->toHaveCount(1)
        ->and($conversation->messages->first()->conversation->is($conversation))->toBeTrue()
        ->and($conversation->messages->first()->user->is($user))->toBeTrue()
        ->and($message->toolCalls)->toHaveCount(1)
        ->and($message->toolCalls->first()->arguments)->toBe(['status' => 'approved', 'len' => 5, 'sha256_8' => 'abcd1234'])
        ->and($message->feedback)->toHaveCount(1)
        ->and($message->feedback->first()->rating)->toBe(1);
});

test('usage daily terhubung ke user dan casting tipe bekerja', function () {
    $user = User::factory()->create();
    $usage = AssistantUsageDaily::create([
        'user_id' => $user->id,
        'date' => '2026-12-05',
        'requests' => 4,
        'tokens_in' => 1200,
        'tokens_out' => 800,
    ]);

    $usage->refresh();

    expect($usage->user->is($user))->toBeTrue()
        ->and($usage->date->toDateString())->toBe('2026-12-05')
        ->and($usage->requests)->toBe(4)
        ->and($usage->tokens_in)->toBe(1200);
});

test('soft delete conversation bekerja dan purge menghapus isi pesan', function () {
    $conversation = AssistantConversation::factory()->create();
    $message = AssistantMessage::factory()
        ->fromAssistant()
        ->done()
        ->create(['conversation_id' => $conversation->id]);

    $conversation->delete();

    expect(AssistantConversation::query()->find($conversation->id))->toBeNull()
        ->and(AssistantConversation::withTrashed()->find($conversation->id))->not->toBeNull();

    $message->update([
        'content' => null,
    ]);
    $conversation->forceFill(['content_purged_at' => now()])->saveQuietly();

    $conversation->refresh();
    $message->refresh();

    expect($message->content)->toBeNull()
        ->and($conversation->content_purged_at)->not->toBeNull()
        ->and($conversation->trashed())->toBeTrue();
});

test('unique (message_id, user_id) pada feedback menolak duplikasi', function () {
    $user = User::factory()->create();
    $message = AssistantMessage::factory()->create([
        'user_id' => $user->id,
        'conversation_id' => AssistantConversation::factory()->create(['user_id' => $user->id])->id,
    ]);

    AssistantFeedback::create([
        'message_id' => $message->id,
        'user_id' => $user->id,
        'rating' => -1,
    ]);

    expect(fn () => AssistantFeedback::create([
        'message_id' => $message->id,
        'user_id' => $user->id,
        'rating' => 1,
    ]))->toThrow(QueryException::class);
});

test('unique (user_id, date) pada usage daily menolak duplikasi', function () {
    $user = User::factory()->create();

    AssistantUsageDaily::create([
        'user_id' => $user->id,
        'date' => '2026-12-05',
    ]);

    expect(fn () => AssistantUsageDaily::create([
        'user_id' => $user->id,
        'date' => '2026-12-05',
    ]))->toThrow(QueryException::class);
});

test('unique hash pada knowledge chunk menolak duplikasi', function () {
    $hash = str_repeat('a', 64);

    AssistantKnowledgeChunk::create([
        'source' => 'panduan-asisten',
        'anchor' => 'pengenalan',
        'heading' => 'Pengenalan',
        'content' => 'Isi panduan pengenalan.',
        'locale' => 'id',
        'hash' => $hash,
    ]);

    expect(fn () => AssistantKnowledgeChunk::create([
        'source' => 'panduan-asisten',
        'anchor' => 'pengenalan-2',
        'heading' => 'Pengenalan lanjutan',
        'content' => 'Isi berbeda tetapi hash sama.',
        'locale' => 'id',
        'hash' => $hash,
    ]))->toThrow(QueryException::class);
});

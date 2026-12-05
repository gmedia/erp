<?php

use App\Models\AssistantConversation;
use App\Models\AssistantFeedback;
use App\Models\AssistantMessage;
use App\Models\AssistantToolCall;
use App\Models\AssistantUsageDaily;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\Guard\AssistantTurnLock;
use App\Services\Assistant\Guard\AssistantUsageTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('assistant');

beforeEach(function () {
    Cache::flush();
});

test('rate limiter assistant dan assistant-stream terdaftar dan tanpa batas saat testing', function () {
    $request = Request::create('/api/assistant/conversations', 'POST');

    foreach (['assistant', 'assistant-stream'] as $name) {
        $limit = RateLimiter::limiter($name);

        expect($limit)->toBeCallable();

        $result = $limit($request);
        $limits = is_array($result) ? $result : [$result];

        expect($limits)->not->toBeEmpty()
            ->and($limits[0]->maxAttempts)->toBe(PHP_INT_MAX);
    }
});

test('turn lock per pengguna: acquire sukses, acquire kedua gagal, release pemilik lain ditolak', function () {
    $lock = app(AssistantTurnLock::class);
    $owner = (string) Str::ulid();

    expect($lock->acquireForUser(1, $owner))->toBeTrue()
        ->and($lock->acquireForUser(1, (string) Str::ulid()))->toBeFalse()
        ->and($lock->isUserBusy(1))->toBeTrue();

    $lock->releaseForUser(1, (string) Str::ulid());

    expect($lock->isUserBusy(1))->toBeTrue();

    $lock->releaseForUser(1, $owner);

    expect($lock->isUserBusy(1))->toBeFalse()
        ->and($lock->acquireForUser(1, (string) Str::ulid()))->toBeTrue();
});

test('slot instalasi menghormati batas maxConcurrent dan release melepas slot pemilik', function () {
    $lock = app(AssistantTurnLock::class);
    $owners = [];

    for ($i = 0; $i < 2; $i++) {
        $owners[] = (string) Str::ulid();
        expect($lock->acquireInstallationSlot(end($owners), 2))->toBeTrue();
    }

    $extra = (string) Str::ulid();
    expect($lock->acquireInstallationSlot($extra, 2))->toBeFalse();

    $lock->releaseInstallationSlot($owners[0]);

    expect($lock->acquireInstallationSlot($extra, 2))->toBeTrue();
});

test('flag pembatalan markCancelled, isCancelled, clearCancelled bekerja', function () {
    $lock = app(AssistantTurnLock::class);
    $ulid = (string) Str::ulid();

    expect($lock->isCancelled($ulid))->toBeFalse();

    $lock->markCancelled($ulid);
    expect($lock->isCancelled($ulid))->toBeTrue();

    $lock->clearCancelled($ulid);
    expect($lock->isCancelled($ulid))->toBeFalse();
});

test('recordTurn berulang pada tanggal sama menjumlahkan requests dan token dengan benar', function () {
    $tracker = app(AssistantUsageTracker::class);
    $user = User::factory()->create();
    $day = Carbon::parse('2026-12-05 10:00:00');

    $tracker->recordTurn($user->id, 100, 50, $day);
    $row = $tracker->recordTurn($user->id, 200, 25, $day);

    expect($row->requests)->toBe(2)
        ->and($row->tokens_in)->toBe(300)
        ->and($row->tokens_out)->toBe(75)
        ->and(AssistantUsageDaily::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and($tracker->dailyTokensForUser($user->id, $day))->toBe(375)
        ->and($tracker->dailyTokensForInstallation($day))->toBe(375);
});

test('hasExceededDailyBudget true saat melewati budget, false saat di bawah atau budget 0', function () {
    $tracker = app(AssistantUsageTracker::class);
    $user = User::factory()->create();
    $day = Carbon::parse('2026-12-05 10:00:00');

    Setting::set('assistant_daily_budget_units', 100);
    $tracker->recordTurn($user->id, 60, 20, $day);

    expect($tracker->hasExceededDailyBudget($user->id, $day))->toBeFalse();

    $tracker->recordTurn($user->id, 30, 10, $day);

    expect($tracker->hasExceededDailyBudget($user->id, $day))->toBeTrue();

    Setting::set('assistant_daily_budget_units', 0);

    expect($tracker->hasExceededDailyBudget($user->id, $day))->toBeFalse();
});

test('assistant:prune mengosongkan isi percakapan lama dan mempertahankan metadata', function () {
    $user = User::factory()->create();

    $old = AssistantConversation::factory()->create([
        'user_id' => $user->id,
        'created_at' => now()->subDays(120),
    ]);
    $oldMessage = AssistantMessage::factory()->fromAssistant()->done()->create([
        'conversation_id' => $old->id,
        'user_id' => $user->id,
        'content' => 'isi lama',
        'tokens_in' => 42,
        'created_at' => now()->subDays(120),
    ]);
    $oldTool = AssistantToolCall::create([
        'message_id' => $oldMessage->id,
        'tool' => 'vehicle_loan.search',
        'arguments' => ['status' => 'approved'],
        'status' => 'ok',
    ]);
    $oldFeedback = AssistantFeedback::create([
        'message_id' => $oldMessage->id,
        'user_id' => $user->id,
        'rating' => 1,
        'comment' => 'komentar lama',
    ]);

    $fresh = AssistantConversation::factory()->create([
        'user_id' => $user->id,
        'created_at' => now()->subDays(10),
    ]);
    $freshMessage = AssistantMessage::factory()->fromAssistant()->done()->create([
        'conversation_id' => $fresh->id,
        'user_id' => $user->id,
        'content' => 'isi baru',
        'created_at' => now()->subDays(10),
    ]);

    $this->artisan('assistant:prune')->assertSuccessful();

    $oldMessage->refresh();
    $oldTool->refresh();
    $oldFeedback->refresh();
    $old->refresh();

    expect($oldMessage->content)->toBeNull()
        ->and($oldMessage->tokens_in)->toBe(42)
        ->and($oldTool->arguments)->toBeNull()
        ->and($oldTool->tool)->toBe('vehicle_loan.search')
        ->and($oldFeedback->comment)->toBeNull()
        ->and($oldFeedback->rating)->toBe(1)
        ->and($old->content_purged_at)->not->toBeNull();

    $freshMessage->refresh();
    $fresh->refresh();

    expect($freshMessage->content)->toBe('isi baru')
        ->and($fresh->content_purged_at)->toBeNull();
});

test('assistant:prune menghormati opsi --days', function () {
    $user = User::factory()->create();
    $conversation = AssistantConversation::factory()->create([
        'user_id' => $user->id,
        'created_at' => now()->subDays(10),
    ]);
    $message = AssistantMessage::factory()->fromAssistant()->done()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
        'content' => 'isi',
        'created_at' => now()->subDays(10),
    ]);

    $this->artisan('assistant:prune', ['--days' => 5])->assertSuccessful();

    expect($message->refresh()->content)->toBeNull()
        ->and($conversation->refresh()->content_purged_at)->not->toBeNull();
});

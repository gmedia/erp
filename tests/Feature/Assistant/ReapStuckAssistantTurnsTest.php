<?php

use App\Console\Commands\ReapStuckAssistantTurnsCommand;
use App\Jobs\Assistant\RunAssistantTurnJob;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;
use App\Services\Assistant\AssistantOrchestrator;
use App\Services\Assistant\AssistantTurnStreamBuffer;
use App\Services\Assistant\Guard\AssistantTurnLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('assistant');

beforeEach(function () {
    Cache::flush();
});

afterEach(function () {
    Carbon::setTestNow();
});

function makeStuckRunningMessage(User $user, Carbon $updatedAt): AssistantMessage
{
    $conversation = AssistantConversation::factory()->create(['user_id' => $user->id]);
    $message = AssistantMessage::factory()->fromAssistant()->create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
        'status' => AssistantMessage::STATUS_RUNNING,
        'content' => null,
    ]);

    AssistantMessage::query()->whereKey($message->getKey())->update([
        'created_at' => $updatedAt,
        'updated_at' => $updatedAt,
    ]);

    return $message->fresh();
}

function overlapLockForMessage(AssistantMessage $message)
{
    $key = (new WithoutOverlapping('assistant:user:' . $message->user_id))
        ->expireAfter(180)
        ->getLockKey(new RunAssistantTurnJob((int) $message->getKey(), (int) $message->user_id));

    return Cache::lock($key, 180);
}

test('assistant:reap-stuck terdaftar sebagai command artisan dan dijadwalkan tiap 5 menit tanpa overlap', function () {
    expect(Artisan::all())->toHaveKey('assistant:reap-stuck');

    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'assistant:reap-stuck'));

    expect($events)->toHaveCount(1);

    $event = $events->first();
    expect($event->expression)->toBe('*/5 * * * *')
        ->and($event->getSummaryForDisplay())->toBe('reap-stuck-assistant-turns')
        ->and((bool) $event->withoutOverlapping)->toBeTrue();
});

test('assistant:reap-stuck menandai pesan running 10 menit sebagai failed timeout, emit event failed sekali, dan idempoten', function () {
    $user = User::factory()->create();
    $stuck = makeStuckRunningMessage($user, now()->subMinutes(10));
    $buffer = app(AssistantTurnStreamBuffer::class);
    $ulid = (string) $stuck->ulid;

    $this->artisan('assistant:reap-stuck')
        ->expectsOutput('Reaped 1 stuck assistant messages.')
        ->assertExitCode(ReapStuckAssistantTurnsCommand::SUCCESS);

    $stuck->refresh();
    expect($stuck->status)->toBe(AssistantMessage::STATUS_FAILED)
        ->and($stuck->finish_reason)->toBe('error')
        ->and($stuck->error_code)->toBe(AssistantOrchestrator::ERROR_TIMEOUT);

    $events = array_values(array_filter(
        $buffer->since($ulid),
        fn (array $event) => $event['type'] === 'failed',
    ));
    expect($events)->toHaveCount(1)
        ->and($events[0]['payload']['error_code'])->toBe(AssistantOrchestrator::ERROR_TIMEOUT);

    $this->artisan('assistant:reap-stuck')
        ->expectsOutput('Reaped 0 stuck assistant messages.')
        ->assertExitCode(ReapStuckAssistantTurnsCommand::SUCCESS);

    $failedEvents = array_values(array_filter(
        $buffer->since($ulid),
        fn (array $event) => $event['type'] === 'failed',
    ));
    expect($failedEvents)->toHaveCount(1);
});

test('assistant:reap-stuck tidak menyentuh pesan running yang masih baru (1 menit)', function () {
    $user = User::factory()->create();
    $fresh = makeStuckRunningMessage($user, now()->subMinute());

    $this->artisan('assistant:reap-stuck')->assertExitCode(0);

    expect($fresh->fresh()->status)->toBe(AssistantMessage::STATUS_RUNNING)
        ->and(app(AssistantTurnStreamBuffer::class)->since((string) $fresh->ulid))->toBe([]);
});

test('opsi --minutes yang tidak valid mengembalikan exit code 2 tanpa mengubah pesan', function (string|int $minutes) {
    $user = User::factory()->create();
    $stuck = makeStuckRunningMessage($user, now()->subMinutes(10));

    $this->artisan('assistant:reap-stuck', ['--minutes' => $minutes])->assertExitCode(2);

    expect($stuck->fresh()->status)->toBe(AssistantMessage::STATUS_RUNNING);
})->with(['0', '-1', '61', 'abc', '1.5', '', 0, -1, 61]);

test('opsi --minutes menerima integer maupun string dari Artisan::call', function () {
    $this->artisan('assistant:reap-stuck', ['--minutes' => 3])->assertExitCode(0);
    $this->artisan('assistant:reap-stuck', ['--minutes' => '5'])->assertExitCode(0);
    $this->artisan('assistant:reap-stuck', ['--minutes' => 5])->assertExitCode(0);
});

test('lock dari giliran yang lebih baru (baru 1 menit) tidak dilepas oleh reaper', function () {
    $turnLock = app(AssistantTurnLock::class);
    $user = User::factory()->create();

    $oldMessage = makeStuckRunningMessage($user, now()->subMinutes(10));

    Carbon::setTestNow(now()->subMinutes(10));
    $oldOverlap = overlapLockForMessage($oldMessage);
    expect($oldOverlap->get())->toBeTrue();
    Carbon::setTestNow();

    $userLockToken = (string) Str::ulid();
    $slotToken = $userLockToken;
    expect($turnLock->acquireForUser($user->id, $userLockToken, 180))->toBeTrue()
        ->and($turnLock->acquireInstallationSlot($slotToken, 4, 180))->toBeTrue();

    $newerOverlapLock = overlapLockForMessage($oldMessage);
    expect($newerOverlapLock->get())->toBeTrue();

    $this->artisan('assistant:reap-stuck')->assertExitCode(0);

    expect($oldMessage->fresh()->status)->toBe(AssistantMessage::STATUS_FAILED)
        ->and(Cache::store()->get('assistant:user:' . $user->id))->toBe($userLockToken)
        ->and(Cache::store()->get('assistant:slot:1'))->toBe($slotToken);

    $probe = overlapLockForMessage($oldMessage);
    expect($probe->get())->toBeFalse('Lock WithoutOverlapping milik giliran baru tidak boleh dilepas.');

    $newerOverlapLock->release();
    $turnLock->releaseForUser($user->id, $userLockToken);
    $turnLock->releaseInstallationSlot($slotToken);
});

test('lock overlap lama yang sudah melewati TTL 180 detik sudah kedaluwarsa saat reaper berjalan dengan --minutes=3', function () {
    $user = User::factory()->create();
    $stuck = makeStuckRunningMessage($user, now()->subMinutes(10));

    $start = Carbon::now()->subMinutes(10);
    Carbon::setTestNow($start);
    $expiredLock = overlapLockForMessage($stuck);
    expect($expiredLock->get())->toBeTrue();

    Carbon::setTestNow($start->copy()->addSeconds(181));
    $probe = overlapLockForMessage($stuck);
    expect($probe->get())->toBeTrue('Lock TTL 180 detik harus sudah kedaluwarsa setelah 181 detik.');
    $probe->release();

    Carbon::setTestNow();

    expect(DB::table('assistant_messages')->where('id', $stuck->id)->value('status'))->toBe(AssistantMessage::STATUS_RUNNING);

    $this->artisan('assistant:reap-stuck')->assertExitCode(0);

    expect($stuck->fresh()->status)->toBe(AssistantMessage::STATUS_FAILED);
});

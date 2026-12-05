<?php

namespace App\Jobs\Assistant;

use App\Models\AssistantMessage;
use App\Models\User;
use App\Services\Assistant\AssistantOrchestrator;
use App\Services\Assistant\AssistantTurnStreamBuffer;
use App\Services\Assistant\Guard\AssistantTurnLock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Menjalankan satu giliran Asisten di queue worker (F0b-2a, rancangan v4 §3.2, §6.5).
 *
 * Tidak bergantung pada sesi/Auth: pengguna dimuat dari `userId`. Lock giliran
 * dan slot instalasi dilepas di `finally` (dan di `failed()`) memakai token owner.
 */
class RunAssistantTurnJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 120;

    public function __construct(
        public int $assistantMessageId,
        public int $userId,
        public ?string $lockToken = null,
    ) {}

    public static function dispatchForMessage(AssistantMessage $message, ?string $lockToken = null): PendingDispatch
    {
        return self::dispatch((int) $message->getKey(), (int) $message->user_id, $lockToken)
            ->onConnection((string) config('assistant.queue_connection', 'assistant'))
            ->onQueue((string) config('assistant.queue', 'assistant'))
            ->afterCommit();
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('assistant:user:' . $this->userId))->dontRelease()->expireAfter(180),
        ];
    }

    public function handle(AssistantOrchestrator $orchestrator, AssistantTurnLock $lock, AssistantTurnStreamBuffer $buffer): void
    {
        $message = AssistantMessage::query()->with('conversation')->find($this->assistantMessageId);

        if ($message === null) {
            $this->releaseLocks($lock, $buffer, null);

            return;
        }

        $ulid = (string) $message->ulid;

        try {
            // Dibatalkan saat masih queued: tandai cancelled tanpa memanggil LLM.
            if ($lock->isCancelled($ulid)) {
                AssistantMessage::query()
                    ->whereKey($message->getKey())
                    ->where('status', AssistantMessage::STATUS_QUEUED)
                    ->update([
                        'status' => AssistantMessage::STATUS_CANCELLED,
                        'finish_reason' => 'cancelled',
                    ]);

                return;
            }

            $claimed = AssistantMessage::query()
                ->whereKey($message->getKey())
                ->where('status', AssistantMessage::STATUS_QUEUED)
                ->update(['status' => AssistantMessage::STATUS_RUNNING]);

            if ($claimed === 0) {
                return;
            }

            $message->refresh();
            $user = User::query()->findOrFail($this->userId);

            $orchestrator->run($message, $user);
        } finally {
            $this->releaseLocks($lock, $buffer, $message);
        }
    }

    /**
     * Gagal di luar orchestrator (mis. timeout worker): tandai failed bila masih aktif.
     */
    public function failed(?Throwable $exception): void
    {
        $lock = app(AssistantTurnLock::class);
        $buffer = app(AssistantTurnStreamBuffer::class);
        $message = AssistantMessage::query()->find($this->assistantMessageId);

        if ($message !== null) {
            $updated = AssistantMessage::query()
                ->whereKey($message->getKey())
                ->whereIn('status', [AssistantMessage::STATUS_QUEUED, AssistantMessage::STATUS_RUNNING])
                ->update([
                    'status' => AssistantMessage::STATUS_FAILED,
                    'finish_reason' => 'error',
                    'error_code' => 'job_failed',
                ]);

            if ($updated > 0) {
                $buffer->append((string) $message->ulid, 'failed', ['error_code' => 'job_failed']);
            }
        }

        $this->releaseLocks($lock, $buffer, $message);
    }

    /**
     * Lepas lock giliran pengguna, slot instalasi, dan bersihkan flag cancel.
     */
    private function releaseLocks(AssistantTurnLock $lock, AssistantTurnStreamBuffer $buffer, ?AssistantMessage $message): void
    {
        if ($this->lockToken !== null) {
            $lock->releaseForUser($this->userId, $this->lockToken);
            $lock->releaseInstallationSlot($this->lockToken);
        }

        if ($message !== null) {
            $lock->clearCancelled((string) $message->ulid);
        }
    }
}

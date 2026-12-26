<?php

namespace App\Console\Commands;

use App\Http\Controllers\Assistant\AssistantTurnController;
use App\Jobs\Assistant\RunAssistantTurnJob;
use App\Models\AssistantMessage;
use App\Services\Assistant\AssistantOrchestrator;
use App\Services\Assistant\AssistantTurnStreamBuffer;
use App\Services\Assistant\Guard\AssistantTurnLock;
use Illuminate\Console\Command;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Menandai pesan Asisten yang macet di status running sebagai failed (timeout).
 *
 * User lock dan slot instalasi memakai owner token acak yang tidak disimpan di
 * baris pesan dan punya TTL 180 detik: keduanya dibiarkan kedaluwarsa lewat TTL.
 * Lock WithoutOverlapping tidak pernah di-forceRelease agar lock milik giliran
 * yang lebih baru tidak ikut terlepas.
 */
class ReapStuckAssistantTurnsCommand extends Command
{
    protected $signature = 'assistant:reap-stuck {--minutes=3 : Umur minimum pesan running (menit) sebelum ditandai gagal}';

    protected $description = 'Tandai pesan running Asisten yang melewati umur minimum sebagai gagal (assistant.timeout)';

    public function handle(): int
    {
        $minutes = $this->validatedMinutes();

        if ($minutes === null) {
            $this->error('Opsi --minutes harus berupa bilangan bulat antara 1 dan 60.');

            return self::INVALID;
        }

        $cutoff = now()->subSeconds($minutes * 60);
        $buffer = app(AssistantTurnStreamBuffer::class);
        $turnLock = app(AssistantTurnLock::class);
        $lockTtl = AssistantTurnController::LOCK_TTL_SECONDS;
        $reaped = 0;

        AssistantMessage::query()
            ->where('role', AssistantMessage::ROLE_ASSISTANT)
            ->where('status', AssistantMessage::STATUS_RUNNING)
            ->where('updated_at', '<', $cutoff)
            ->chunkById(200, /** @param Collection<int, AssistantMessage> $messages */ function (Collection $messages) use (&$reaped, $buffer, $turnLock, $lockTtl): void {
                foreach ($messages as $message) {
                    $didReap = DB::transaction(function () use ($message, $buffer, $turnLock, $lockTtl): bool {
                        $updated = AssistantMessage::query()
                            ->whereKey($message->getKey())
                            ->where('status', AssistantMessage::STATUS_RUNNING)
                            ->update([
                                'status' => AssistantMessage::STATUS_FAILED,
                                'finish_reason' => 'error',
                                'error_code' => AssistantOrchestrator::ERROR_TIMEOUT,
                            ]);

                        if ($updated !== 1) {
                            return false;
                        }

                        $ulid = (string) $message->ulid;
                        $buffer->append($ulid, 'failed', [
                            'error_code' => AssistantOrchestrator::ERROR_TIMEOUT,
                            'provider_code' => null,
                        ]);

                        $turnLock->clearCancelled($ulid);
                        $this->releaseOverlapLockIfUnheld($message, $lockTtl);

                        return true;
                    });

                    if ($didReap) {
                        $reaped++;
                    }
                }
            });

        $this->info("Reaped {$reaped} stuck assistant messages.");

        return self::SUCCESS;
    }

    private function validatedMinutes(): ?int
    {
        $raw = $this->input->getOption('minutes');

        if (! is_int($raw) && ! is_string($raw)) {
            return null;
        }

        if (is_string($raw) && trim($raw) === '') {
            return null;
        }

        $validated = filter_var(is_string($raw) ? trim($raw) : $raw, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 60],
        ]);

        return $validated === false ? null : (int) $validated;
    }

    private function releaseOverlapLockIfUnheld(AssistantMessage $message, int $lockTtl): void
    {
        $overlapKey = (new WithoutOverlapping('assistant:user:' . $message->user_id))
            ->expireAfter($lockTtl)
            ->getLockKey(new RunAssistantTurnJob((int) $message->getKey(), (int) $message->user_id));

        $lock = Cache::lock($overlapKey, $lockTtl);

        if ($lock->get()) {
            $lock->release();
        }
    }
}

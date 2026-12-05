<?php

namespace App\Console\Commands;

use App\Models\AssistantConversation;
use App\Models\AssistantFeedback;
use App\Models\AssistantMessage;
use App\Models\AssistantToolCall;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retensi isi percakapan Asisten (F0b-3, rancangan v4 §3.2, temuan B11).
 *
 * Hanya KONTEN yang dikosongkan (teks pesan, komentar feedback, argumen tool call).
 * Baris metadata/audit (tokens, tool, status, rating, duration, model, ulid) dipertahankan.
 */
class PruneAssistantHistoryCommand extends Command
{
    protected $signature = 'assistant:prune {--days= : Override hari retensi (default config assistant.retention_days atau 90)}';

    protected $description = 'Kosongkan isi percakapan Asisten yang melewati masa retensi (metadata dipertahankan)';

    public function handle(): int
    {
        $days = $this->retentionDays();
        $cutoff = now()->subDays($days);

        $purgedConversations = 0;

        AssistantConversation::query()
            ->whereNull('content_purged_at')
            ->where('created_at', '<', $cutoff)
            ->chunkById(200, function ($conversations) use (&$purgedConversations) {
                foreach ($conversations as $conversation) {
                    DB::transaction(function () use ($conversation) {
                        $messageIds = AssistantMessage::query()
                            ->where('conversation_id', $conversation->id)
                            ->pluck('id');

                        AssistantMessage::query()
                            ->whereIn('id', $messageIds)
                            ->update(['content' => null]);

                        AssistantFeedback::query()
                            ->whereIn('message_id', $messageIds)
                            ->update(['comment' => null]);

                        AssistantToolCall::query()
                            ->whereIn('message_id', $messageIds)
                            ->update(['arguments' => null]);

                        $conversation->forceFill(['content_purged_at' => now()])->save();
                    });

                    $purgedConversations++;
                }
            });

        $this->info("Retensi Asisten {$days} hari: {$purgedConversations} percakapan dikosongkan isinya.");

        return self::SUCCESS;
    }

    private function retentionDays(): int
    {
        $option = $this->option('days');

        if ($option !== null && $option !== '') {
            return max(1, (int) $option);
        }

        return max(1, (int) config('assistant.retention_days', 90));
    }
}

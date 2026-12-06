<?php

namespace App\Http\Controllers\Assistant;

use App\Assistant\AssistantSettings;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Assistant\Concerns\AuthorizesAssistantAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\AssistantStreamRequest;
use App\Http\Requests\Assistant\StoreAssistantMessageRequest;
use App\Http\Resources\Assistant\AssistantMessageResource;
use App\Jobs\Assistant\RunAssistantTurnJob;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Setting;
use App\Services\Assistant\AssistantSseStreamResponder;
use App\Services\Assistant\AssistantTurnStreamBuffer;
use App\Services\Assistant\Guard\AssistantTurnLock;
use App\Services\Assistant\Guard\AssistantUsageTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Giliran Asisten: kirim pesan, stream progres, dan batalkan (F0b-2b, §6.5).
 */
class AssistantTurnController extends Controller
{
    use AuthorizesAssistantAccess;

    public const TITLE_MAX_LENGTH = 80;

    public const LOCK_TTL_SECONDS = 180;

    public function __construct(
        private readonly AssistantTurnLock $lock,
        private readonly AssistantUsageTracker $usage,
        private readonly AssistantTurnStreamBuffer $buffer,
        private readonly AssistantSseStreamResponder $sseResponder,
    ) {}

    public function store(StoreAssistantMessageRequest $request, AssistantConversation $conversation): JsonResponse
    {
        $this->authorizeAssistantConversation('postMessage', $conversation);

        $user = $request->user();

        if (! $this->isLlmModeEnabled()) {
            throw new ApiErrorException(422, 'assistant.llm_unavailable', 'Asisten AI belum tersedia dalam mode LLM.');
        }

        if ($this->usage->hasExceededDailyBudget($user->id)) {
            throw new ApiErrorException(429, 'assistant.quota_exceeded', 'Kuota harian Asisten AI sudah habis.');
        }

        $ownerToken = (string) Str::ulid();

        if (! $this->lock->acquireForUser($user->id, $ownerToken, self::LOCK_TTL_SECONDS)) {
            throw new ApiErrorException(429, 'assistant.turn_in_progress', 'Masih ada giliran Asisten yang berjalan.');
        }

        if (! $this->lock->acquireInstallationSlot($ownerToken, $this->maxSlots(), self::LOCK_TTL_SECONDS)) {
            $this->lock->releaseForUser($user->id, $ownerToken);

            throw new ApiErrorException(429, 'assistant.installation_busy', 'Asisten AI sedang sibuk. Coba lagi sebentar.');
        }

        try {
            [$userMessage, $assistantMessage] = DB::transaction(function () use ($request, $conversation, $user, $ownerToken): array {
                $content = $request->content();

                $userMessage = AssistantMessage::query()->create([
                    'conversation_id' => $conversation->getKey(),
                    'user_id' => $user->id,
                    'role' => AssistantMessage::ROLE_USER,
                    'content' => $content,
                    'status' => AssistantMessage::STATUS_DONE,
                ]);

                $assistantMessage = AssistantMessage::query()->create([
                    'conversation_id' => $conversation->getKey(),
                    'user_id' => $user->id,
                    'role' => AssistantMessage::ROLE_ASSISTANT,
                    'content' => null,
                    'status' => AssistantMessage::STATUS_QUEUED,
                ]);

                $conversation->forceFill([
                    'title' => $conversation->title ?? Str::limit($content, self::TITLE_MAX_LENGTH, ''),
                    'last_message_at' => now(),
                    'page_context' => $request->pageContext() ?? $conversation->page_context,
                ])->save();

                RunAssistantTurnJob::dispatchForMessage($assistantMessage, $ownerToken);

                return [$userMessage, $assistantMessage];
            });
        } catch (Throwable $exception) {
            $this->lock->releaseForUser($user->id, $ownerToken);
            $this->lock->releaseInstallationSlot($ownerToken);

            throw $exception;
        }

        return response()->json([
            'message_ulid' => $assistantMessage->ulid,
            'conversation_ulid' => $conversation->ulid,
            'user_message' => (new AssistantMessageResource($userMessage))->resolve(),
            'assistant_message' => (new AssistantMessageResource($assistantMessage))->resolve(),
        ], 202);
    }

    public function stream(AssistantStreamRequest $request, AssistantMessage $message): JsonResponse|StreamedResponse
    {
        $this->authorizeAssistantMessage($message);

        $after = $request->afterSeq();

        if ($request->wantsSse()) {
            return $this->sseResponder->respond($message, $after);
        }

        $events = $this->buffer->since((string) $message->ulid, $after);
        $finished = $this->isTerminal($message->status);

        $lastSeq = $events === [] ? $after : (int) end($events)['seq'];

        $response = response()->json([
            'message_ulid' => $message->ulid,
            'status' => $message->status,
            'content' => $message->content,
            'finish_reason' => $message->finish_reason,
            'error_code' => $message->error_code,
            'tokens_in' => $message->tokens_in,
            'tokens_out' => $message->tokens_out,
            'tokens_estimated' => $message->tokens_estimated,
            'draft_actions' => $message->draft_actions ?? [],
            'last_seq' => $lastSeq,
            'events' => $events,
            'finished' => $finished,
        ]);

        $response->headers->set('Cache-Control', 'no-store');

        if (! $finished) {
            $response->headers->set('Retry-After', '1');
        }

        return $response;
    }

    public function cancel(Request $request, AssistantMessage $message): JsonResponse
    {
        $this->authorizeAssistantMessage($message);

        $ulid = (string) $message->ulid;

        // Flag dulu agar worker yang sedang berjalan melihat pembatalan di iterasi berikutnya.
        $this->lock->markCancelled($ulid);

        $cancelled = AssistantMessage::query()
            ->whereKey($message->getKey())
            ->where('status', AssistantMessage::STATUS_QUEUED)
            ->update([
                'status' => AssistantMessage::STATUS_CANCELLED,
                'finish_reason' => 'cancelled',
            ]);

        if ($cancelled > 0) {
            $this->buffer->append($ulid, 'cancelled', []);

            return response()->json(['message_ulid' => $ulid, 'status' => AssistantMessage::STATUS_CANCELLED]);
        }

        $message->refresh();

        if ($message->status === AssistantMessage::STATUS_RUNNING) {
            return response()->json(['message_ulid' => $ulid, 'status' => 'cancelling'], 202);
        }

        return response()->json(['message_ulid' => $ulid, 'status' => $message->status]);
    }

    private function isLlmModeEnabled(): bool
    {
        return (bool) Setting::get('assistant_enabled', false)
            && (string) Setting::get('assistant_mode', AssistantSettings::MODE_OFF) === AssistantSettings::MODE_LLM;
    }

    private function isTerminal(string $status): bool
    {
        return in_array($status, [
            AssistantMessage::STATUS_DONE,
            AssistantMessage::STATUS_FAILED,
            AssistantMessage::STATUS_CANCELLED,
        ], true);
    }

    private function maxSlots(): int
    {
        return max(4, (int) config('assistant.max_installation_slots', 4));
    }
}

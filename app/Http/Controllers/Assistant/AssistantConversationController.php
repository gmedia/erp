<?php

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Assistant\Concerns\AuthorizesAssistantAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\StoreAssistantConversationRequest;
use App\Http\Resources\Assistant\AssistantConversationResource;
use App\Http\Resources\Assistant\AssistantMessageResource;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssistantConversationController extends Controller
{
    use AuthorizesAssistantAccess;

    public const PAGE_SIZE = 20;

    public function index(Request $request): JsonResponse
    {
        $conversations = AssistantConversation::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE);

        return response()->json([
            'data' => AssistantConversationResource::collection($conversations->getCollection())->resolve(),
            'meta' => [
                'current_page' => $conversations->currentPage(),
                'last_page' => $conversations->lastPage(),
                'total' => $conversations->total(),
            ],
        ]);
    }

    public function store(StoreAssistantConversationRequest $request): JsonResponse
    {
        $conversation = AssistantConversation::query()->create([
            'user_id' => $request->user()->id,
            'title' => null,
            'locale' => app()->getLocale() === 'en' ? 'en' : 'id',
            'page_context' => $request->validated('page_context'),
        ]);

        return response()->json(
            (new AssistantConversationResource($conversation))->resolve(),
            201,
        );
    }

    public function show(AssistantConversation $conversation): JsonResponse
    {
        $this->authorizeAssistantConversation('view', $conversation);

        $messages = AssistantMessage::query()
            ->where('conversation_id', $conversation->getKey())
            ->orderBy('id')
            ->get();

        return response()->json([
            'conversation' => (new AssistantConversationResource($conversation))->resolve(),
            'messages' => AssistantMessageResource::collection($messages)->resolve(),
        ]);
    }

    /**
     * Hapus percakapan: purge isi (content/comment/arguments) lalu soft-delete.
     * Metadata (status, tokens, tool stats) tetap untuk admin usage.
     */
    public function destroy(AssistantConversation $conversation): JsonResponse
    {
        $this->authorizeAssistantConversation('delete', $conversation);

        DB::transaction(function () use ($conversation): void {
            $messageIds = AssistantMessage::query()
                ->where('conversation_id', $conversation->getKey())
                ->pluck('id');

            AssistantMessage::query()
                ->whereIn('id', $messageIds)
                ->update(['content' => null]);

            DB::table('assistant_feedback')
                ->whereIn('message_id', $messageIds)
                ->update(['comment' => null]);

            DB::table('assistant_tool_calls')
                ->whereIn('message_id', $messageIds)
                ->update(['arguments' => null]);

            $conversation->forceFill([
                'content_purged_at' => now(),
            ])->save();

            $conversation->delete();
        });

        return response()->json(null, 204);
    }
}

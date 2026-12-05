<?php

namespace App\Http\Resources\Assistant;

use App\Models\AssistantConversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AssistantConversation
 */
class AssistantConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var AssistantConversation $conversation */
        $conversation = $this->resource;

        return [
            'id' => $conversation->id,
            'ulid' => $conversation->ulid,
            'title' => $conversation->title,
            'locale' => $conversation->locale,
            'page_context' => $conversation->page_context,
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
            'content_purged_at' => $conversation->content_purged_at?->toIso8601String(),
            'created_at' => $conversation->created_at?->toIso8601String(),
        ];
    }
}

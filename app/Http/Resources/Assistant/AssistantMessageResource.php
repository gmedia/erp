<?php

namespace App\Http\Resources\Assistant;

use App\Models\AssistantMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AssistantMessage
 */
class AssistantMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var AssistantMessage $message */
        $message = $this->resource;

        return [
            'id' => $message->id,
            'ulid' => $message->ulid,
            'role' => $message->role,
            'content' => $message->content,
            'status' => $message->status,
            'finish_reason' => $message->finish_reason,
            'error_code' => $message->error_code,
            'tokens_in' => $message->tokens_in,
            'tokens_out' => $message->tokens_out,
            'tokens_estimated' => $message->tokens_estimated,
            'draft_actions' => $message->draft_actions ?? [],
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }
}

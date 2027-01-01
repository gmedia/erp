<?php

namespace App\Http\Resources\SupportTickets;

use App\Models\SupportTicketComment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SupportTicketComment
 */
class SupportTicketCommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $authorName = $this->author_type === SupportTicketComment::AUTHOR_STAFF
            ? $this->authorUser?->name
            : $this->portalAccount?->name;

        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'author_type' => $this->author_type,
            'author_user_id' => $this->author_user_id,
            'portal_account_id' => $this->portal_account_id,
            'author_name' => $authorName,
            'body' => $this->body,
            'is_internal' => $this->is_internal,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

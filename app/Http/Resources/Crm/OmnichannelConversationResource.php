<?php

namespace App\Http\Resources\Crm;

use App\Models\OmnichannelConversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Percakapan omnichannel (T6C-CRM-PR3, #1454). `ulid` adalah kunci URL publik;
 * `id` tetap tersedia untuk FK (Rule 10).
 *
 * @property OmnichannelConversation $resource
 *
 * @mixin OmnichannelConversation
 */
class OmnichannelConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $conversation = $this->resource;

        return [
            'id' => $conversation->id,
            'ulid' => $conversation->ulid,
            'company_id' => $conversation->company_id,
            'branch_id' => $conversation->branch_id,
            'omnichannel_channel_id' => $conversation->omnichannel_channel_id,
            'contact_name' => $conversation->contact_name,
            'contact_handle' => $conversation->contact_handle,
            'crm_lead_id' => $conversation->crm_lead_id,
            'crm_opportunity_id' => $conversation->crm_opportunity_id,
            'customer_id' => $conversation->customer_id,
            'assigned_user_id' => $conversation->assigned_user_id,
            'status' => $conversation->status,
            'unread_count' => (int) $conversation->unread_count,
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
            'channel' => $conversation->channel->only(['id', 'ulid', 'name', 'channel_type']),
            'assignee' => $conversation->assignee?->only(['id', 'name']),
            'lead' => $conversation->lead?->only(['id', 'ulid', 'lead_number', 'company_name']),
            'opportunity' => $conversation->opportunity?->only(['id', 'ulid', 'opportunity_number', 'title']),
            'customer' => $conversation->customer?->only(['id', 'name']),
            'company' => $conversation->company?->only(['id', 'name']),
            'branch' => $conversation->branch?->only(['id', 'name']),
            'messages_count' => (int) ($conversation->messages_count ?? 0),
            'created_at' => $conversation->created_at?->toIso8601String(),
            'updated_at' => $conversation->updated_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Resources\Crm;

use App\Models\OmnichannelMessage;
use App\Services\Omnichannel\PiiPseudonymizer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pesan omnichannel (T6C-CRM-PR3, #1454).
 *
 * @property OmnichannelMessage $resource
 *
 * @mixin OmnichannelMessage
 */
class OmnichannelMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $message = $this->resource;
        $metadata = $message->metadata;

        if (is_array($metadata)) {
            $names = is_string($message->sender_name) && trim($message->sender_name) !== ''
                ? [$message->sender_name]
                : [];
            $metadata = (new PiiPseudonymizer('message:' . $message->ulid))
                ->pseudonymizeArray($metadata, null, $names);
        }

        return [
            'id' => $message->id,
            'ulid' => $message->ulid,
            'omnichannel_conversation_id' => $message->omnichannel_conversation_id,
            'direction' => $message->direction,
            'sender_name' => $message->sender_name,
            'sender_handle' => $message->sender_handle,
            'body' => $message->body,
            'attachments' => $message->attachments,
            'external_message_id' => $message->external_message_id,
            'metadata' => $metadata,
            'pii_redacted' => (bool) $message->pii_redacted,
            'sent_at' => $message->sent_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
            'updated_at' => $message->updated_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Resources\SupportTickets;

use App\Models\SupportTicketEscalation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SupportTicketEscalation
 */
class SupportTicketEscalationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'company_id' => $this->company_id,
            'branch_id' => $this->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null),
            'support_ticket_id' => $this->support_ticket_id,
            'ticket' => $this->whenLoaded('ticket', fn () => [
                'id' => $this->ticket->id,
                'ulid' => $this->ticket->ulid,
                'ticket_number' => $this->ticket->ticket_number,
                'subject' => $this->ticket->subject,
            ]),
            'sla_type' => $this->sla_type,
            'level' => $this->level,
            'idempotency_key' => $this->idempotency_key,
            'escalated_to_user_id' => $this->escalated_to_user_id,
            'escalated_to' => $this->whenLoaded('escalatedTo', fn () => $this->escalatedTo ? [
                'id' => $this->escalatedTo->id,
                'name' => $this->escalatedTo->name,
            ] : null),
            'previous_priority' => $this->previous_priority,
            'new_priority' => $this->new_priority,
            'notes' => $this->notes,
            'triggered_at' => $this->triggered_at->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

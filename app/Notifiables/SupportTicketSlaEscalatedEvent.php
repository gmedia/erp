<?php

namespace App\Notifiables;

use App\Contracts\NotifiableEvent;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * In-app notification for a support ticket SLA warning or breach (#2361).
 */
class SupportTicketSlaEscalatedEvent implements NotifiableEvent
{
    /**
     * @param  Collection<int, User>  $audience
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        private readonly SupportTicket $ticket,
        private readonly string $idempotencyKey,
        private readonly Collection $audience,
        private readonly array $payload,
    ) {}

    public function eventKey(): string
    {
        return 'support_ticket.sla_escalated';
    }

    public function audience(): Collection
    {
        return $this->audience;
    }

    public function channels(): array
    {
        return ['database'];
    }

    public function payload(): array
    {
        return $this->payload;
    }

    public function targetUrl(): string
    {
        return '/support-tickets/' . $this->ticket->ulid;
    }

    public function dedupeIdentity(): string
    {
        return $this->idempotencyKey;
    }
}

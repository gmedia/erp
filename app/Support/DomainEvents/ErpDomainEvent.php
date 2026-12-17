<?php

declare(strict_types=1);

namespace App\Support\DomainEvents;

use Carbon\CarbonImmutable;

/**
 * Amplop event domain ERP yang dipancarkan hanya setelah transaksi bisnis commit
 * (T8B-BPA1, #1636). Immutable dan netral terhadap organisasi; payload hanya berisi
 * nilai skalar yang sudah disaring daftar-putih webhook.
 */
final readonly class ErpDomainEvent
{
    public CarbonImmutable $occurredAt;

    /**
     * @param  array<string, scalar|null>  $payload
     */
    public function __construct(
        public string $eventName,
        public int $companyId,
        public ?int $branchId,
        public ?string $subjectType,
        public int|string|null $subjectId,
        public ?string $subjectUlid,
        public array $payload,
        public string $idempotencyKey,
        public int $hopDepth = 0,
        ?CarbonImmutable $occurredAt = null,
    ) {
        $this->occurredAt = $occurredAt ?? CarbonImmutable::now();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'event_name' => $this->eventName,
            'company_id' => $this->companyId,
            'branch_id' => $this->branchId,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'subject_ulid' => $this->subjectUlid,
            'payload' => $this->payload,
            'idempotency_key' => $this->idempotencyKey,
            'hop_depth' => $this->hopDepth,
            'occurred_at' => $this->occurredAt->toIso8601String(),
        ];
    }
}

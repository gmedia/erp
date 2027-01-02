<?php

namespace App\Notifiables;

use App\Contracts\NotifiableEvent;
use App\Models\BudgetThresholdAlert;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Notifikasi peringatan ambang anggaran (#2357). Dedupe mengikuti idempotency_key peringatan
 * sehingga pengiriman ulang tidak menggandakan notifikasi.
 */
class BudgetThresholdAlertEvent implements NotifiableEvent
{
    /**
     * @param  Collection<int, User>  $audience
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        private readonly BudgetThresholdAlert $alert,
        private readonly Collection $audience,
        private readonly array $payload,
    ) {}

    public function eventKey(): string
    {
        return 'budget.threshold_alert';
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
        return '/budgets';
    }

    public function dedupeIdentity(): string
    {
        return $this->alert->idempotency_key;
    }
}

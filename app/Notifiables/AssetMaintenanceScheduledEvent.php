<?php

namespace App\Notifiables;

use App\Contracts\NotifiableEvent;
use App\Models\AssetMaintenanceSchedule;
use App\Models\User;
use Illuminate\Support\Collection;

class AssetMaintenanceScheduledEvent implements NotifiableEvent
{
    /**
     * @param  Collection<int, User>  $audience
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        private readonly AssetMaintenanceSchedule $schedule,
        private readonly string $forDate,
        private readonly Collection $audience,
        private readonly array $payload,
    ) {}

    public function eventKey(): string
    {
        return 'asset_maintenance.scheduled';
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
        return '/asset-maintenances';
    }

    public function dedupeIdentity(): string
    {
        return 'schedule-' . $this->schedule->id . '-for-' . $this->forDate;
    }
}

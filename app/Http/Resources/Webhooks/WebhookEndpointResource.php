<?php

namespace App\Http\Resources\Webhooks;

use App\Models\WebhookEndpoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Representasi endpoint webhook untuk admin. TIDAK PERNAH memuat `signing_secret`/`previous_secret`;
 * secret baru hanya ditambahkan controller (`signing_secret`) pada respons create/rotate.
 *
 * @mixin WebhookEndpoint
 */
class WebhookEndpointResource extends JsonResource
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
            'branch' => $this->whenLoaded('branch', fn () => $this->branch === null ? null : [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ]),
            'name' => $this->name,
            'url' => $this->url,
            'events' => $this->events,
            'is_active' => $this->is_active,
            'consecutive_failures' => $this->consecutive_failures,
            'disabled_at' => $this->disabled_at?->toIso8601String(),
            'disabled_reason' => $this->disabled_reason,
            'last_delivered_at' => $this->last_delivered_at?->toIso8601String(),
            'rotation_grace_active' => $this->hasActivePreviousSecret(),
            'previous_secret_expires_at' => $this->hasActivePreviousSecret()
                ? $this->previous_secret_expires_at?->toIso8601String()
                : null,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

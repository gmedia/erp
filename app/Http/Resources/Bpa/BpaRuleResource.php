<?php

declare(strict_types=1);

namespace App\Http\Resources\Bpa;

use App\Models\BpaRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Representasi aturan Visual BPA (T8B-BPA2, #1641).
 *
 * @mixin BpaRule
 */
class BpaRuleResource extends JsonResource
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
            'description' => $this->description,
            'event_name' => $this->event_name,
            'conditions_json' => $this->conditions_json,
            'actions_json' => $this->actions_json,
            'conditions' => $this->conditions_json,
            'actions' => $this->actions_json,
            'priority' => $this->priority,
            'is_active' => $this->is_active,
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'executions_count' => $this->whenCounted('executions'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

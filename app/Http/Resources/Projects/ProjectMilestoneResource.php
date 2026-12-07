<?php

namespace App\Http\Resources\Projects;

use App\Models\ProjectMilestone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Milestone proyek (T4C-PR1, #1073).
 *
 * @property ProjectMilestone $resource
 *
 * @mixin ProjectMilestone
 */
class ProjectMilestoneResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $milestone = $this->resource;

        return [
            'id' => $milestone->id,
            'ulid' => $milestone->ulid,
            'project_id' => $milestone->project_id,
            'sequence' => $milestone->sequence,
            'name' => $milestone->name,
            'description' => $milestone->description,
            'due_date' => $milestone->due_date?->toDateString(),
            'amount' => $milestone->amount,
            'percentage' => $milestone->percentage,
            'status' => $milestone->status,
            'customer_invoice_id' => $milestone->customer_invoice_id,
            'created_at' => $milestone->created_at?->toIso8601String(),
            'updated_at' => $milestone->updated_at?->toIso8601String(),
        ];
    }
}

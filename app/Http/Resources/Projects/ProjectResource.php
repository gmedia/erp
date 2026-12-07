<?php

namespace App\Http\Resources\Projects;

use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Proyek (T4C-PR1, #1073). Pemanggil WAJIB eager-load {@see Project::RESOURCE_RELATIONS}.
 *
 * @property Project $resource
 *
 * @mixin Project
 */
class ProjectResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $project = $this->resource;

        return [
            'id' => $project->id,
            'ulid' => $project->ulid,
            'project_number' => $project->project_number,
            'name' => $project->name,
            'description' => $project->description,
            'billing_type' => $project->billing_type,
            'status' => $project->status,
            'contract_value' => $project->contract_value,
            'budget_amount' => $project->budget_amount,
            'start_date' => $project->start_date?->toDateString(),
            'target_end_date' => $project->target_end_date?->toDateString(),
            'actual_end_date' => $project->actual_end_date?->toDateString(),
            'attachment_path' => $project->attachment_path,
            'branch' => $project->branch?->only(['id', 'name']),
            'department' => $project->department?->only(['id', 'name']),
            'customer' => $project->customer?->only(['id', 'name']),
            'sales_order' => $project->salesOrder?->only(['id', 'ulid', 'order_number']),
            'project_manager' => $project->projectManager?->only(['id', 'name']),
            'currency' => $project->currency?->only(['id', 'code', 'name']),
            'created_at' => $project->created_at?->toIso8601String(),
            'updated_at' => $project->updated_at?->toIso8601String(),
        ];
    }
}

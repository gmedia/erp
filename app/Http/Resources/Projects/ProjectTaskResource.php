<?php

namespace App\Http\Resources\Projects;

use App\Models\ProjectTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Tugas WBS proyek (T4C-PR1, #1073).
 *
 * @property ProjectTask $resource
 *
 * @mixin ProjectTask
 */
class ProjectTaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $task = $this->resource;

        return [
            'id' => $task->id,
            'ulid' => $task->ulid,
            'project_id' => $task->project_id,
            'parent_task_id' => $task->parent_task_id,
            'code' => $task->code,
            'name' => $task->name,
            'description' => $task->description,
            'status' => $task->status,
            'estimated_hours' => $task->estimated_hours,
            'budget_amount' => $task->budget_amount,
            'start_date' => $task->start_date?->toDateString(),
            'due_date' => $task->due_date?->toDateString(),
            'sort_order' => $task->sort_order,
            'created_at' => $task->created_at?->toIso8601String(),
            'updated_at' => $task->updated_at?->toIso8601String(),
        ];
    }
}

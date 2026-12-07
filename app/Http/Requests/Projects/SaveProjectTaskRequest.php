<?php

namespace App\Http\Requests\Projects;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Validation\Rule;

/**
 * Validasi store & update tugas WBS (T4C-PR1, #1073). `parent_task_id` wajib milik proyek yang sama;
 * pemeriksaan siklus dijalankan controller setelah validasi dasar lulus.
 */
class SaveProjectTaskRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(Project $project, ?ProjectTask $task = null): array
    {
        $required = $task === null ? ['bail', 'required'] : ['bail', 'sometimes', 'required'];

        return [
            'code' => [...$required, 'string', 'max:30', Rule::unique('project_tasks', 'code')->where('project_id', $project->id)->ignore($task?->id)],
            'name' => [...$required, 'string', 'max:160'],
            'description' => ['bail', 'sometimes', 'nullable', 'string', 'max:5000'],
            'status' => ['bail', 'sometimes', 'nullable', 'string', Rule::in(ProjectTask::STATUSES)],
            'parent_task_id' => ['bail', 'sometimes', 'nullable', 'integer:strict', 'min:1', Rule::exists('project_tasks', 'id')->where('project_id', $project->id)],
            'estimated_hours' => ['bail', 'sometimes', 'nullable', 'numeric', 'regex:/\A\d{1,8}(\.\d{1,2})?\z/'],
            'budget_amount' => ProjectRuleSet::money(false),
            'start_date' => ProjectRuleSet::date(false),
            'due_date' => ProjectRuleSet::date(false),
            'sort_order' => ['bail', 'sometimes', 'nullable', 'integer:strict', 'min:0', 'max:1000000'],
        ];
    }
}

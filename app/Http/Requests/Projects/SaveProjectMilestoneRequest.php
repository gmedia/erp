<?php

namespace App\Http\Requests\Projects;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Validation\Rule;

/**
 * Validasi store & update milestone proyek (T4C-PR1, #1073). Status `billed` tidak dapat diisi lewat API.
 */
class SaveProjectMilestoneRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(Project $project, ?ProjectMilestone $milestone = null): array
    {
        $required = $milestone === null ? ['bail', 'required'] : ['bail', 'sometimes', 'required'];

        return [
            'sequence' => [...$required, 'integer:strict', 'min:1', 'max:9999', Rule::unique('project_milestones', 'sequence')->where('project_id', $project->id)->ignore($milestone?->id)],
            'name' => [...$required, 'string', 'max:160'],
            'description' => ['bail', 'sometimes', 'nullable', 'string', 'max:5000'],
            'due_date' => ProjectRuleSet::date(false),
            'amount' => ProjectRuleSet::money(false),
            'percentage' => ProjectRuleSet::percent(),
            'status' => ['bail', 'sometimes', 'nullable', 'string', Rule::in(ProjectMilestone::WRITABLE_STATUSES)],
        ];
    }
}

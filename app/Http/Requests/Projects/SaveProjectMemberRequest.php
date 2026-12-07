<?php

namespace App\Http\Requests\Projects;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Project;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Validation\Rule;

/**
 * Validasi store & update anggota proyek (T4C-PR1, #1073). `employee_id` hanya saat store (unik per proyek).
 */
class SaveProjectMemberRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(Project $project, bool $isCreate): array
    {
        return [
            'employee_id' => $isCreate
                ? ['bail', 'required', 'integer:strict', 'min:1', 'exists:employees,id', Rule::unique('project_members', 'employee_id')->where('project_id', $project->id)]
                : ['prohibited'],
            'role' => ['bail', 'sometimes', 'nullable', 'string', 'max:60'],
            'hourly_cost_rate' => ProjectRuleSet::money(false),
            'hourly_bill_rate' => ProjectRuleSet::money(false),
            'is_active' => ['bail', 'sometimes', 'nullable', 'boolean'],
        ];
    }
}

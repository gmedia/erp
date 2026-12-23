<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectMemberRequest;
use App\Http\Resources\Projects\ProjectMemberResource;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Anggota tim proyek (T4C-PR1, #1073). Satu karyawan satu kali per proyek (unique komposit).
 */
class ProjectMemberController extends Controller
{
    use ResolvesCompanyScope;
    use ScopesProjectChildren;

    /** @var list<string> */
    private const NOT_NULL_DEFAULTED = ['role', 'hourly_cost_rate', 'hourly_bill_rate', 'is_active'];

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $members = $project->members()
            ->with('employee')
            ->orderBy('id')
            ->paginate($this->perPage($request));

        return ProjectMemberResource::collection($members)->response();
    }

    public function show(Project $project, ProjectMember $member): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $member);

        return $this->present($member);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate(SaveProjectMemberRequest::rulesFor($project, isCreate: true));

        $member = ProjectMember::query()->create([
            ...ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED),
            'project_id' => $project->id,
        ]);

        return $this->present($member, 201);
    }

    public function update(Request $request, Project $project, ProjectMember $member): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $member);

        $validated = $request->validate(SaveProjectMemberRequest::rulesFor($project, isCreate: false));

        // Pertahanan berlapis: employee_id tidak pernah ikut diperbarui (immutable).
        unset($validated['employee_id']);

        $member->update(ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED));

        return $this->present($member);
    }

    public function destroy(Project $project, ProjectMember $member): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $member);

        return $this->destroyModel($member);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    protected function payloadReferences(): array
    {
        return [
            'employee_id' => Employee::class,
        ];
    }

    private function present(ProjectMember $member, int $status = 200): JsonResponse
    {
        return (new ProjectMemberResource($member->refresh()->load('employee')))->response()->setStatusCode($status);
    }
}

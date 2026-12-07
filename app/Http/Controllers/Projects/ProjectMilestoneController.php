<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectMilestoneRequest;
use App\Http\Resources\Projects\ProjectMilestoneResource;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Milestone penagihan proyek (T4C-PR1, #1073). Milestone yang sudah ditagih bersifat final (422).
 */
class ProjectMilestoneController extends Controller
{
    use ScopesProjectChildren;

    /** @var list<string> */
    private const NOT_NULL_DEFAULTED = ['status', 'amount'];

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $milestones = $project->milestones()
            ->orderBy('sequence')
            ->paginate($this->perPage($request));

        return ProjectMilestoneResource::collection($milestones)->response();
    }

    public function show(Project $project, ProjectMilestone $milestone): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $milestone);

        return $this->present($milestone);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate(SaveProjectMilestoneRequest::rulesFor($project));

        $milestone = ProjectMilestone::query()->create([
            ...ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED),
            'project_id' => $project->id,
        ]);

        return $this->present($milestone->refresh(), 201);
    }

    public function update(Request $request, Project $project, ProjectMilestone $milestone): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $milestone);
        $this->guardNotBilled($milestone);

        $validated = $request->validate(SaveProjectMilestoneRequest::rulesFor($project, $milestone));

        $milestone->update(ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED));

        return $this->present($milestone->refresh());
    }

    public function destroy(Project $project, ProjectMilestone $milestone): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $milestone);
        $this->guardNotBilled($milestone);

        return $this->destroyModel($milestone);
    }

    private function guardNotBilled(ProjectMilestone $milestone): void
    {
        if ($milestone->isBilled()) {
            throw ApiErrorException::translated(422, 'projects.milestone_billed', 'projects.milestone_billed');
        }
    }

    private function present(ProjectMilestone $milestone, int $status = 200): JsonResponse
    {
        return (new ProjectMilestoneResource($milestone))->response()->setStatusCode($status);
    }
}

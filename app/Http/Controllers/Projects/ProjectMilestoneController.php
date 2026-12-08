<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectMilestoneRequest;
use App\Http\Resources\Projects\ProjectMilestoneResource;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Milestone penagihan proyek (T4C-PR1, #1073). Milestone yang sudah ditagih bersifat final (422).
 */
class ProjectMilestoneController extends Controller
{
    use ResolvesCompanyScope;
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

        return DB::transaction(function () use ($request, $project): JsonResponse {
            $locked = $this->lockProject($project);

            $validated = $request->validate(SaveProjectMilestoneRequest::rulesFor($locked));

            $milestone = ProjectMilestone::query()->create([
                ...ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED),
                'project_id' => $locked->id,
            ]);

            return $this->present($milestone->refresh(), 201);
        });
    }

    public function update(Request $request, Project $project, ProjectMilestone $milestone): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $milestone);

        return DB::transaction(function () use ($request, $project, $milestone): JsonResponse {
            $locked = $this->lockProject($project);
            $current = $this->lockMilestone($locked, $milestone);
            $this->guardNotBilled($current);

            $validated = $request->validate(SaveProjectMilestoneRequest::rulesFor($locked, $current));

            $current->update(ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED));

            return $this->present($current->refresh());
        });
    }

    public function destroy(Project $project, ProjectMilestone $milestone): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $milestone);

        return DB::transaction(function () use ($project, $milestone): JsonResponse {
            $locked = $this->lockProject($project);
            $current = $this->lockMilestone($locked, $milestone);
            $this->guardNotBilled($current);

            return $this->destroyModel($current);
        });
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function lockProject(Project $project): Project
    {
        return Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Baca ulang milestone dengan lock agar status `billed` yang terbaru yang dicek (bukan salinan basi).
     */
    private function lockMilestone(Project $project, ProjectMilestone $milestone): ProjectMilestone
    {
        return ProjectMilestone::query()
            ->where('project_id', $project->id)
            ->whereKey($milestone->id)
            ->lockForUpdate()
            ->firstOrFail();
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

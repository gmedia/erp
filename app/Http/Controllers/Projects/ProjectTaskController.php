<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectTaskRequest;
use App\Http\Resources\Projects\ProjectTaskResource;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Support\Projects\ProjectRuleSet;
use App\Support\Projects\ProjectTaskHierarchy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tugas WBS proyek (T4C-PR1, #1073). Hierarki dijaga dari siklus (DFS) dan wajib satu proyek.
 */
class ProjectTaskController extends Controller
{
    use ScopesProjectChildren;

    /** @var list<string> */
    private const NOT_NULL_DEFAULTED = ['status', 'estimated_hours', 'budget_amount', 'sort_order'];

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $tasks = $project->tasks()
            ->when(is_string($request->input('status')) && $request->input('status') !== '', fn ($query) => $query->where('status', (string) $request->input('status')))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($this->perPage($request));

        return ProjectTaskResource::collection($tasks)->response();
    }

    public function show(Project $project, ProjectTask $task): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $task);

        return $this->present($task);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate(SaveProjectTaskRequest::rulesFor($project));
        $this->assertDatesOrdered($validated, null);

        $task = ProjectTask::query()->create([
            ...ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED),
            'project_id' => $project->id,
        ]);

        return $this->present($task->refresh(), 201);
    }

    public function update(Request $request, Project $project, ProjectTask $task): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $task);

        $validated = $request->validate(SaveProjectTaskRequest::rulesFor($project, $task));
        $this->assertDatesOrdered($validated, $task);

        if (isset($validated['parent_task_id'])
            && ProjectTaskHierarchy::wouldCreateCycle((int) $project->id, (int) $task->id, (int) $validated['parent_task_id'])) {
            throw ApiErrorException::translated(422, 'projects.task_cycle', 'projects.task_cycle');
        }

        $task->update(ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED));

        return $this->present($task->refresh());
    }

    public function destroy(Project $project, ProjectTask $task): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $task);

        if ($task->children()->exists()) {
            throw ApiErrorException::translated(422, 'projects.task_has_children', 'projects.task_has_children');
        }

        return $this->destroyModel($task);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertDatesOrdered(array $validated, ?ProjectTask $current): void
    {
        $resolve = fn (string $key): ?string => array_key_exists($key, $validated)
            ? ($validated[$key] === null ? null : (string) $validated[$key])
            : $current?->{$key}?->toDateString();

        ProjectRuleSet::assertOrdered($resolve('start_date'), $resolve('due_date'), 'due_date');
    }

    private function present(ProjectTask $task, int $status = 200): JsonResponse
    {
        return (new ProjectTaskResource($task))->response()->setStatusCode($status);
    }
}

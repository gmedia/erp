<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectTaskRequest;
use App\Http\Resources\Projects\ProjectTaskResource;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Support\Projects\ProjectCostReferences;
use App\Support\Projects\ProjectRuleSet;
use App\Support\Projects\ProjectTaskHierarchy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Tugas WBS proyek (T4C-PR1, #1073). Hierarki dijaga dari siklus (DFS) dan wajib satu proyek.
 */
class ProjectTaskController extends Controller
{
    use ResolvesCompanyScope;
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

        // Kunci baris proyek: validasi parent_task_id dan penulisan serial terhadap mutasi WBS lain.
        return DB::transaction(function () use ($request, $project): JsonResponse {
            $locked = $this->lockProject($project);

            $validated = $request->validate(SaveProjectTaskRequest::rulesFor($locked));
            $this->assertDatesOrdered($validated, null);

            $task = ProjectTask::query()->create([
                ...ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED),
                'project_id' => $locked->id,
            ]);

            return $this->present($task->refresh(), 201);
        });
    }

    public function update(Request $request, Project $project, ProjectTask $task): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $task);

        return DB::transaction(function () use ($request, $project, $task): JsonResponse {
            $locked = $this->lockProject($project);
            $current = ProjectTask::query()->where('project_id', $locked->id)->whereKey($task->id)->firstOrFail();

            $validated = $request->validate(SaveProjectTaskRequest::rulesFor($locked, $current));
            $this->assertDatesOrdered($validated, $current);

            // Cek siklus di dalam lock agar update A->B dan B->A paralel tidak membentuk A <-> B.
            if (isset($validated['parent_task_id'])
                && ProjectTaskHierarchy::wouldCreateCycle((int) $locked->id, (int) $current->id, (int) $validated['parent_task_id'])) {
                throw ApiErrorException::translated(422, 'projects.task_cycle', 'projects.task_cycle');
            }

            $current->update(ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED));

            return $this->present($current->refresh());
        });
    }

    public function destroy(Project $project, ProjectTask $task): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ensureChildBelongsToProject($project, $task);

        return DB::transaction(function () use ($project, $task): JsonResponse {
            $locked = $this->lockProject($project);
            $current = ProjectTask::query()->where('project_id', $locked->id)->whereKey($task->id)->firstOrFail();

            // Cek ulang di dalam lock: sub-tugas baru tidak boleh memicu 500 restrictOnDelete().
            if ($current->children()->exists()) {
                throw ApiErrorException::translated(422, 'projects.task_has_children', 'projects.task_has_children');
            }

            if (ProjectCostReferences::existsForTask((int) $current->id)) {
                throw ApiErrorException::translated(422, 'projects.task_has_cost_references', 'projects.task_has_cost_references');
            }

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

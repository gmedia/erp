<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\SaveProjectAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectRequest;
use App\Http\Resources\Projects\ProjectResource;
use App\Models\Project;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Proyek (T4C-PR1, #1073). Branch-scoped: record di luar cabang user -> 404, cabang tujuan terlarang -> 403.
 */
class ProjectController extends Controller
{
    use ScopesProjectChildren;

    public function index(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';
        $customerId = $request->query('customer_id');

        $projects = Project::query()
            ->with(Project::RESOURCE_RELATIONS)
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('project_number', 'like', $term)
                ->orWhere('name', 'like', $term)))
            ->when(is_string($request->input('status')) && $request->input('status') !== '', fn ($query) => $query->where('status', (string) $request->input('status')))
            ->when(is_string($request->input('billing_type')) && $request->input('billing_type') !== '', fn ($query) => $query->where('billing_type', (string) $request->input('billing_type')))
            ->when(is_numeric($customerId), fn ($query) => $query->where('customer_id', (int) $customerId))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return ProjectResource::collection($projects)->response();
    }

    public function show(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        return $this->present($project);
    }

    public function store(Request $request, SaveProjectAction $action): JsonResponse
    {
        // Cakupan cabang tujuan diperiksa SEBELUM validasi agar keberadaan data cabang lain tidak bocor.
        $rawBranchId = $request->input('branch_id');
        $this->ensureTargetBranchAllowed(is_int($rawBranchId) ? $rawBranchId : (is_string($rawBranchId) && ctype_digit($rawBranchId) ? (int) $rawBranchId : null), $this->resolveBranchScope(null));

        $validated = $request->validate(SaveProjectRequest::rulesFor(isCreate: true));
        $this->assertDatesOrdered($validated, null);

        return $this->present($action->create($validated), 201);
    }

    public function update(Request $request, Project $project, SaveProjectAction $action): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate(SaveProjectRequest::rulesFor(isCreate: false));
        $this->assertDatesOrdered($validated, $project);

        return $this->present($action->update($project, $validated));
    }

    public function destroy(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        if ($project->tasks()->exists()) {
            throw ApiErrorException::translated(422, 'projects.has_tasks', 'projects.has_tasks');
        }

        if ($project->milestones()->where(fn ($query) => $query->where('status', 'billed')->orWhereNotNull('customer_invoice_id'))->exists()) {
            throw ApiErrorException::translated(422, 'projects.has_billed_milestones', 'projects.has_billed_milestones');
        }

        return $this->destroyModel($project);
    }

    /**
     * Urutan tanggal: tanggal yang tidak dikirim (PUT parsial) jatuh ke nilai proyek saat ini.
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertDatesOrdered(array $validated, ?Project $current): void
    {
        $resolve = fn (string $key): ?string => array_key_exists($key, $validated)
            ? ($validated[$key] === null ? null : (string) $validated[$key])
            : $current?->{$key}?->toDateString();

        $start = $resolve('start_date');

        ProjectRuleSet::assertOrdered($start, $resolve('target_end_date'), 'target_end_date');
        ProjectRuleSet::assertOrdered($start, $resolve('actual_end_date'), 'actual_end_date');
    }

    private function present(Project $project, int $status = 200): JsonResponse
    {
        $project->load(Project::RESOURCE_RELATIONS);

        return (new ProjectResource($project))->response()->setStatusCode($status);
    }
}

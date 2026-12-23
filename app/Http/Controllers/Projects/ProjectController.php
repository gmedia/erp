<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\SaveProjectAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectRequest;
use App\Http\Resources\Projects\ProjectResource;
use App\Models\Employee;
use App\Models\Project;
use App\Support\Company\CompanyQueryScope;
use App\Support\Projects\ProjectCostReferences;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Proyek (T4C-PR1, #1073). Branch-scoped: record di luar cabang user -> 404, cabang tujuan terlarang -> 403.
 */
class ProjectController extends Controller
{
    use ResolvesCompanyScope;
    use ScopesProjectChildren;

    public function index(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';
        $customerId = $request->query('customer_id');

        $projects = Project::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->with(Project::RESOURCE_RELATIONS)
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('project_number', 'like', $term)
                ->orWhere('name', 'like', $term)))
            ->when(is_string($request->input('status')) && $request->input('status') !== '', fn ($query) => $query->where('status', (string) $request->input('status')))
            ->when(is_string($request->input('billing_type')) && $request->input('billing_type') !== '', fn ($query) => $query->where('billing_type', (string) $request->input('billing_type')))
            ->when(is_string($customerId) && preg_match('/\A[1-9]\d*\z/', $customerId) === 1, fn ($query) => $query->where('customer_id', (int) $customerId))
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
        $targetBranchId = is_int($rawBranchId) ? $rawBranchId : (is_string($rawBranchId) && ctype_digit($rawBranchId) ? (int) $rawBranchId : null);
        $this->ensureTargetBranchAllowed($targetBranchId, $this->resolveBranchScope(null));

        $validated = $request->validate(SaveProjectRequest::rulesFor(isCreate: true, branchId: $targetBranchId));
        $this->assertDatesOrdered($validated, null);

        return $this->present($action->create($validated), 201);
    }

    public function update(Request $request, Project $project, SaveProjectAction $action): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate(SaveProjectRequest::rulesFor(isCreate: false, branchId: (int) $project->branch_id));
        $this->assertDatesOrdered($validated, $project);

        return $this->present($action->update($project, $validated));
    }

    public function destroy(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        // Kunci baris proyek lalu cek ulang di dalam lock agar tugas/milestone baru tidak lolos di antara cek dan hapus.
        return DB::transaction(function () use ($project): JsonResponse {
            $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            if ($locked->tasks()->exists()) {
                throw ApiErrorException::translated(422, 'projects.has_tasks', 'projects.has_tasks');
            }

            if ($locked->milestones()->where(fn ($query) => $query->where('status', 'billed')->orWhereNotNull('customer_invoice_id'))->exists()) {
                throw ApiErrorException::translated(422, 'projects.has_billed_milestones', 'projects.has_billed_milestones');
            }

            if ($locked->timesheetEntries()->exists()) {
                throw ApiErrorException::translated(422, 'projects.has_timesheet_entries', 'projects.has_timesheet_entries');
            }

            // Jejak audit GL: baris jurnal/klaim/tagihan yang menautkan proyek ini menolak hapus (FK restrictOnDelete).
            if (ProjectCostReferences::existsForProject((int) $locked->id)) {
                throw ApiErrorException::translated(422, 'projects.has_cost_references', 'projects.has_cost_references');
            }

            return $this->destroyModel($locked);
        });
    }

    protected function payloadReferences(): array
    {
        return [
            'project_manager_id' => Employee::class,
        ];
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
        $project->loadMissing(Project::RESOURCE_RELATIONS);

        return (new ProjectResource($project))->response()->setStatusCode($status);
    }
}

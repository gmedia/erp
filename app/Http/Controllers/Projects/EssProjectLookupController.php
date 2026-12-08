<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Support\Treasury\EmployeeBranchScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lookup proyek & tugas WBS untuk self-service timesheet (#1111). User ESS-only (tanpa izin `project`)
 * hanya melihat proyek yang memenuhi SEMUA: perusahaan sama dengan penempatan aktifnya, cabang sama,
 * dan ia anggota aktif proyek. Selain itu 404/kosong (fail-closed, tanpa kebocoran lintas cabang/perusahaan).
 * Payload minimal: tanpa nilai kontrak/anggaran.
 */
class EssProjectLookupController extends Controller
{
    use ScopesProjectChildren;

    public function projects(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['bail', 'nullable', 'string', 'max:100']]);
        $search = trim((string) ($filters['search'] ?? ''));
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $projects = $this->visibleProjects($request)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $sub) => $sub
                ->where('project_number', 'like', $term)
                ->orWhere('name', 'like', $term)))
            ->orderByDesc('id')
            ->paginate($this->perPage($request), ['id', 'ulid', 'project_number', 'name']);

        return $this->paged($projects);
    }

    public function tasks(Request $request, Project $project): JsonResponse
    {
        abort_unless($this->visibleProjects($request)->whereKey($project->id)->exists(), 404);

        $tasks = $project->tasks()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($this->perPage($request), ['id', 'ulid', 'project_id', 'code', 'name']);

        return $this->paged($tasks);
    }

    /**
     * Bentuk sama dengan koleksi resource (`data` + `meta`) agar `fetchAllPages` dan AsyncSelect tetap bekerja.
     *
     * @param  LengthAwarePaginator<int, mixed>  $page
     */
    private function paged(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * @return Builder<Project>
     */
    private function visibleProjects(Request $request): Builder
    {
        $employee = $request->user()?->employee;

        if (! $employee instanceof Employee) {
            abort(404);
        }

        $employment = Employment::query()
            ->where('employee_id', $employee->id)
            ->where('is_current', true)
            ->first();

        if ($employment === null || $employment->branch_id === null) {
            abort(404);
        }

        $companyId = EmployeeBranchScope::companyIdOf($employment);

        return Project::query()
            ->where('branch_id', (int) $employment->branch_id)
            ->when(
                $companyId !== null,
                fn (Builder $query) => $query->where(fn (Builder $sub) => $sub
                    ->whereNull('company_id')
                    ->orWhere('company_id', $companyId)),
                fn (Builder $query) => $query->whereNull('company_id'),
            )
            ->whereIn('id', ProjectMember::query()
                ->select('project_id')
                ->where('employee_id', $employee->id)
                ->where('is_active', true));
    }
}

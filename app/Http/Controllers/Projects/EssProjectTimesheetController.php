<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\ProjectTimesheetWorkflowAction;
use App\Actions\Projects\SaveProjectTimesheetAction;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectTimesheetRequest;
use App\Http\Resources\Projects\ProjectTimesheetResource;
use App\Models\Employee;
use App\Models\ProjectTimesheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Self-service timesheet proyek (T4C-PR2, #1083). Karyawan HANYA mengakses timesheet miliknya:
 * `employee` selalu diturunkan dari user login di server (payload `employee_id` tidak dipakai).
 * User tanpa profil karyawan, atau timesheet milik orang lain, dijawab 404 (anti-IDOR).
 */
class EssProjectTimesheetController extends Controller
{
    use ScopesProjectChildren;

    public function __construct(
        private readonly SaveProjectTimesheetAction $save,
        private readonly ProjectTimesheetWorkflowAction $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $status = $request->query('status');
        $filters = $request->validate(['search' => ['bail', 'nullable', 'string', 'max:100']]);
        $search = trim((string) ($filters['search'] ?? ''));
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $sheets = ProjectTimesheet::query()
            ->with(ProjectTimesheet::RESOURCE_RELATIONS)
            ->where('employee_id', $employee->id)
            ->when(is_string($status) && $status !== '', fn ($query) => $query->where('status', $status))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('timesheet_number', 'like', $term)
                ->orWhere('notes', 'like', $term)))
            ->orderByDesc('week_start_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return ProjectTimesheetResource::collection($sheets)->response();
    }

    public function show(Request $request, ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->ensureOwnedBy($request, $projectTimesheet);

        return $this->present($projectTimesheet);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $validated = $request->validate(SaveProjectTimesheetRequest::rulesFor(isCreate: true, withEmployee: false));

        return $this->present($this->save->create($employee, $validated, $this->resolveBranchScope(null)), 201);
    }

    public function update(Request $request, ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->ensureOwnedBy($request, $projectTimesheet);

        $validated = $request->validate(SaveProjectTimesheetRequest::rulesFor(isCreate: false, withEmployee: false));

        return $this->present($this->save->update($projectTimesheet, $validated, $this->resolveBranchScope(null)));
    }

    public function destroy(Request $request, ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->ensureOwnedBy($request, $projectTimesheet);

        $this->workflow->delete($projectTimesheet);

        return response()->json(null, 204);
    }

    public function submit(Request $request, ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->ensureOwnedBy($request, $projectTimesheet);

        return $this->present($this->workflow->submit($projectTimesheet, (int) $request->user()?->id));
    }

    private function currentEmployee(Request $request): Employee
    {
        $employee = $request->user()?->employee;

        if (! $employee instanceof Employee) {
            abort(404);
        }

        return $employee;
    }

    private function ensureOwnedBy(Request $request, ProjectTimesheet $timesheet): void
    {
        if ((int) $timesheet->employee_id !== (int) $this->currentEmployee($request)->id) {
            abort(404);
        }
    }

    private function present(ProjectTimesheet $timesheet, int $status = 200): JsonResponse
    {
        $timesheet->loadMissing(ProjectTimesheet::RESOURCE_RELATIONS);

        return (new ProjectTimesheetResource($timesheet))->response()->setStatusCode($status);
    }
}

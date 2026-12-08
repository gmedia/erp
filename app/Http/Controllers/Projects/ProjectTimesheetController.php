<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\PostProjectLaborAbsorptionAction;
use App\Actions\Projects\ProjectTimesheetWorkflowAction;
use App\Actions\Projects\SaveProjectTimesheetAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\SaveProjectTimesheetRequest;
use App\Http\Resources\Projects\ProjectTimesheetResource;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\ProjectTimesheet;
use App\Support\Company\CompanyQueryScope;
use App\Support\Treasury\EmployeeBranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Timesheet proyek untuk admin/manajer (T4C-PR2, #1083). Branch-scoped: di luar cabang user -> 404
 * (dicek SEBELUM validasi body agar tidak ada oracle lintas cabang). Rute memakai ULID.
 */
class ProjectTimesheetController extends Controller
{
    use ResolvesCompanyScope;
    use ScopesProjectChildren;

    public function __construct(
        private readonly SaveProjectTimesheetAction $save,
        private readonly ProjectTimesheetWorkflowAction $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $sheets = ProjectTimesheet::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->with(ProjectTimesheet::RESOURCE_RELATIONS)
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('timesheet_number', 'like', $term)
                ->orWhereHas('employee', fn ($employee) => $employee->where('name', 'like', $term))))
            ->when($this->positiveInt($request->query('employee_id')) !== null, fn ($query) => $query->where('employee_id', $this->positiveInt($request->query('employee_id'))))
            ->when($this->positiveInt($request->query('project_id')) !== null, fn ($query) => $query->whereHas('entries', fn ($entry) => $entry->where('project_id', $this->positiveInt($request->query('project_id')))))
            ->when(is_string($request->query('status')) && $request->query('status') !== '', fn ($query) => $query->where('status', (string) $request->query('status')))
            ->when(is_string($request->query('week_start_date')) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string) $request->query('week_start_date')) === 1, fn ($query) => $query->whereDate('week_start_date', (string) $request->query('week_start_date')))
            ->orderByDesc('week_start_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return ProjectTimesheetResource::collection($sheets)->response();
    }

    public function show(ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->authorizeTimesheet($projectTimesheet);

        return $this->present($projectTimesheet);
    }

    public function store(Request $request): JsonResponse
    {
        // Cakupan cabang karyawan target diperiksa SEBELUM validasi (anti-oracle lintas cabang).
        EmployeeBranchScope::ensureEmployeeInAllowedBranch(
            $request->input('employee_id'),
            fn (?int $recordBranchId, ?int $allowedBranchId) => $this->ensureRecordInAllowedBranch($recordBranchId, $allowedBranchId),
            fn (): ?int => $this->resolveBranchScope(null),
        );

        $this->ensureEmployeeInActiveCompany($request, $request->input('employee_id'));

        $validated = $request->validate(SaveProjectTimesheetRequest::rulesFor(isCreate: true));
        $employee = Employee::query()->findOrFail((int) $validated['employee_id']);

        return $this->present($this->save->create($employee, $validated, $this->resolveBranchScope(null)), 201);
    }

    public function update(Request $request, ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->authorizeTimesheet($projectTimesheet);

        $validated = $request->validate(SaveProjectTimesheetRequest::rulesFor(isCreate: false));

        return $this->present($this->save->update($projectTimesheet, $validated, $this->resolveBranchScope(null)));
    }

    public function destroy(ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->authorizeTimesheet($projectTimesheet);

        $this->workflow->delete($projectTimesheet);

        return response()->json(null, 204);
    }

    public function submit(Request $request, ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->authorizeTimesheet($projectTimesheet);

        return $this->present($this->workflow->submit($projectTimesheet, (int) $request->user()?->id));
    }

    public function absorbLabor(Request $request, ProjectTimesheet $projectTimesheet, PostProjectLaborAbsorptionAction $absorb): JsonResponse
    {
        // Perusahaan + cabang diperiksa lebih dulu: user perusahaan lain tidak boleh memicu jurnal serapan.
        $this->ensureBranchInCompanyScope($request, $projectTimesheet->branch_id !== null ? (int) $projectTimesheet->branch_id : null);

        return $this->present($absorb->execute($projectTimesheet));
    }

    public function approve(Request $request, ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->authorizeTimesheet($projectTimesheet);

        return $this->present($this->workflow->approve($projectTimesheet, (int) $request->user()?->id));
    }

    public function reject(Request $request, ProjectTimesheet $projectTimesheet): JsonResponse
    {
        $this->authorizeTimesheet($projectTimesheet);

        $validated = $request->validate(['reason' => ['bail', 'required', 'string', 'max:1000']]);

        return $this->present($this->workflow->reject($projectTimesheet, (int) $request->user()?->id, (string) $validated['reason']));
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Karyawan target wajib berpenempatan (is_current) di perusahaan aktif; selain itu 404 seragam
     * (anti-oracle lintas perusahaan, dicek SEBELUM validasi). Tanpa penempatan aktif: biarkan action menolak 422.
     */
    private function ensureEmployeeInActiveCompany(Request $request, mixed $employeeId): void
    {
        if (! is_scalar($employeeId) || is_bool($employeeId) || ! is_numeric($employeeId)) {
            return;
        }

        $employment = Employment::query()
            ->with('branch:id,company_id')
            ->where('employee_id', (int) $employeeId)
            ->where('is_current', true)
            ->first();

        if ($employment === null) {
            return;
        }

        $employmentCompanyId = EmployeeBranchScope::companyIdOf($employment) ?? app(CompanyScopeResolver::class)->defaultCompanyId();

        if ($employmentCompanyId !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }
    }

    private function authorizeTimesheet(ProjectTimesheet $timesheet): void
    {
        $this->ensureRecordInAllowedBranch($timesheet->branch_id, $this->resolveBranchScope(null));
    }

    private function positiveInt(mixed $value): ?int
    {
        return is_string($value) && preg_match('/\A[1-9]\d*\z/', $value) === 1 ? (int) $value : null;
    }

    private function present(ProjectTimesheet $timesheet, int $status = 200): JsonResponse
    {
        $timesheet->loadMissing(ProjectTimesheet::RESOURCE_RELATIONS);

        return (new ProjectTimesheetResource($timesheet))->response()->setStatusCode($status);
    }
}

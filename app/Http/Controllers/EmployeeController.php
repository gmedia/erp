<?php

namespace App\Http\Controllers;

use App\Actions\Employees\CheckEmployeeImportStructureAction;
use App\Actions\Employees\ExportEmployeesAction;
use App\Actions\Employees\ImportEmployeesAction;
use App\Actions\Employees\IndexEmployeesAction;
use App\Actions\Employees\SyncEmployeePermissionsAction;
use App\Actions\Hr\SyncBasicSalaryComponentAction;
use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Domain\Employees\EmployeeFilterService;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\GuardsRouteEmployee;
use App\Http\Controllers\Concerns\PersistsCustomFieldValues;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\Concerns\ValidatesCustomFields;
use App\Http\Requests\Employees\CheckEmployeeImportStructureRequest;
use App\Http\Requests\Employees\ExportEmployeeRequest;
use App\Http\Requests\Employees\ImportEmployeeRequest;
use App\Http\Requests\Employees\IndexEmployeeRequest;
use App\Http\Requests\Employees\StoreEmployeeRequest;
use App\Http\Requests\Employees\SyncPermissionsRequest;
use App\Http\Requests\Employees\UpdateEmployeeRequest;
use App\Http\Resources\Employees\EmployeeCollection;
use App\Http\Resources\Employees\EmployeeResource;
use App\Models\Employee;
use App\Models\ShiftRotation;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use App\Support\Company\EmployeeCompanyQueryScope;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for employee management operations.
 *
 * Handles CRUD operations, export functionality, and permission management for employees.
 */
class EmployeeController extends Controller
{
    use GuardsRouteEmployee {
        getMiddleware as protected routeEmployeeMiddleware;
    }
    use PersistsCustomFieldValues;
    use ResolvesBranchScope;

    /**
     * Display a listing of the employees with filtering and sorting.
     *
     * Supports pagination, search, advanced filters (department, position, salary, hire date), and sorting.
     */
    public function index(IndexEmployeeRequest $request): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        $employees = (new IndexEmployeesAction(app(EmployeeFilterService::class)))
            ->execute($request, $this->activeCompanyId($request));

        return (new EmployeeCollection($employees))->response();
    }

    /**
     * Store a newly created employee in storage.
     */
    public function store(StoreEmployeeRequest $request, SyncBasicSalaryComponentAction $syncSalary): JsonResponse
    {
        $validated = $request->validated();
        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $employmentData = $validated['current_employment'] ?? [];
        unset($validated['current_employment']);
        $companyId = $this->customFieldCompanyId($request);
        $ownBranchId = $this->resolveBranchScope(null);

        // Tidak memakai enforceBranchOnStore(): pemegang view_all_companies boleh menempatkan ke perusahaan lain.
        if ($ownBranchId !== null) {
            $employmentData = [...$employmentData, 'branch_id' => $ownBranchId, 'company_id' => $companyId];
        }

        $employee = DB::transaction(function () use ($request, $syncSalary, $validated, $employmentData, $customFields, $companyId): Employee {
            $employee = Employee::create($validated);
            $syncSalary->execute($employee->employments()->create(array_merge($employmentData, ['is_current' => true])));
            $this->persistCustomFields($request, $customFields, 'employees', $employee->id, $companyId);

            return $employee;
        });
        $employee->load('currentEmployment');

        return (new EmployeeResource($employee))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified employee.
     */
    public function show(Employee $employee): JsonResponse
    {
        $employee->load(['currentEmployment.department', 'currentEmployment.position', 'currentEmployment.branch']);

        return (new EmployeeResource($employee))->response();
    }

    /**
     * Update the specified employee in storage.
     */
    public function update(
        UpdateEmployeeRequest $request,
        Employee $employee,
        SyncBasicSalaryComponentAction $syncSalary,
    ): JsonResponse {
        $validated = $request->validated();
        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $employmentData = $validated['current_employment'] ?? [];
        unset($validated['current_employment']);
        $companyId = $this->customFieldCompanyId($request);

        // Pindah perusahaan juga berarti pindah cabang.
        if ($this->resolveBranchScope(null) !== null) {
            $employmentData = Arr::except($employmentData, ['branch_id', 'company_id']);
        }

        DB::transaction(function () use ($request, $syncSalary, $employee, $validated, $employmentData, $customFields, $companyId): void {
            $employee->update($validated);

            if (! empty($employmentData)) {
                $employment = $employee->currentEmployment;
                if ($employment) {
                    $employment->update($employmentData);
                } else {
                    $employment = $employee->employments()->create(array_merge($employmentData, ['is_current' => true]));
                }

                $syncSalary->execute($employment);
            }

            $this->persistCustomFields($request, $customFields, 'employees', $employee->id, $companyId);
        });
        $employee->load('currentEmployment');

        return (new EmployeeResource($employee))->response();
    }

    /**
     * Remove the specified employee from storage.
     */
    public function destroy(Employee $employee): JsonResponse
    {
        return DB::transaction(function () use ($employee): JsonResponse {
            /** @var Employee $locked */
            $locked = Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();

            // Karyawan yang memiliki riwayat penilaian kinerja tidak boleh dihapus (FK restrict, UU PDP).
            if ($locked->appraisals()->exists()) {
                throw ApiErrorException::translated(422, 'employee.in_use', 'employee.in_use');
            }

            // FK shift_rotations.employee_id dan shift_swap_requests.requester/target_employee_id bersifat RESTRICT
            // (T6D-PR5): tolak 422 in-use, bukan 500.
            if (ShiftRotation::query()->where('employee_id', $locked->id)->exists()
                || ShiftSwapRequest::query()
                    ->where('requester_employee_id', $locked->id)
                    ->orWhere('target_employee_id', $locked->id)
                    ->exists()) {
                throw ApiErrorException::translated(422, 'shift_scheduling.employee_in_use', 'shift_scheduling.employee_in_use');
            }

            // Log punch biometrik menahan karyawan (FK restrict, #1405): 422 terlokalisasi, bukan 500 mentah.
            if ($locked->biometricAttendanceLogs()->exists()) {
                throw ApiErrorException::translated(422, 'biometric.employee_in_use', 'biometric.employee_in_use');
            }

            return $this->destroyModel($locked);
        });
    }

    /**
     * Pilihan untuk form lintas cabang, mis. penerima mutasi aset (#1941). Memuat semua karyawan perusahaan aktif,
     * jadi hanya id, NIK, dan nama; pencarian pun hanya pada NIK dan nama.
     */
    public function options(IndexEmployeeRequest $request): JsonResponse
    {
        $search = $request->input('search');
        $id = $request->query('id');

        $employees = Employee::query()
            ->tap(fn (Builder $query) => EmployeeCompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->when(is_string($id) && ctype_digit($id), fn (Builder $query) => $query->whereKey((int) $id))
            ->when(
                is_string($search) && $search !== '',
                fn (Builder $query) => $query->whereAny(['employee_id', 'name'], 'like', '%' . addcslashes($search, '%_\\') . '%'),
            )
            ->orderBy('name')
            ->orderBy('id')
            ->limit(100)
            ->get(['id', 'employee_id', 'name']);

        return response()->json([
            'data' => $employees->map(fn (Employee $employee): array => $employee->only(['id', 'employee_id', 'name'])),
        ]);
    }

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->routeEmployeeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    $this->guardEmploymentPayload($request);

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    /**
     * Export employees to Excel based on filters.
     */
    public function export(ExportEmployeeRequest $request): JsonResponse
    {
        return (new ExportEmployeesAction)->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    /**
     * Import employees from Excel/CSV.
     */
    public function import(ImportEmployeeRequest $request, ConsumeImportSpreadsheetAction $consume): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchScope(null);
        $allCompanies = $branchId === null
            && app(CompanyScopeResolver::class)->userCanViewAllCompanies($request->user());

        $summary = $consume->executeFromRequest(
            $request,
            fn (UploadedFile $file): array => (new ImportEmployeesAction)->execute($file, $companyId, $allCompanies, $branchId),
        );

        return response()->json($summary);
    }

    /**
     * Run an advisory CSV structure check without importing anything.
     */
    public function checkImportStructure(
        CheckEmployeeImportStructureRequest $request,
        ConsumeImportSpreadsheetAction $consume,
    ): JsonResponse {
        $report = $consume->readFromRequest(
            $request,
            fn (UploadedFile $file): array => (new CheckEmployeeImportStructureAction)->execute($file),
        );

        return response()->json($report);
    }

    /**
     * Get permissions for the specified employee.
     *
     * Returns an array of permission IDs assigned to the employee.
     */
    public function permissions(Employee $employee): JsonResponse
    {
        return response()->json($employee->permissions()->pluck('permissions.id'));
    }

    /**
     * Sync permissions for the specified employee.
     *
     * Replaces all current permissions with the provided permission IDs. Adding a permission the user does not hold
     * is refused with 403.
     */
    public function syncPermissions(SyncPermissionsRequest $request, Employee $employee): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        (new SyncEmployeePermissionsAction)->execute($employee, $request->validated('permissions', []), actor: $actor);

        return response()->json(['message' => __('employee_api.permissions_updated')]);
    }

    /**
     * Penempatan hanya boleh di perusahaan aktif. Pemegang `view_all_companies` dikecualikan karena
     * mutasi karyawan antar perusahaan grup adalah proses yang sah.
     */
    private function guardEmploymentPayload(Request $request): void
    {
        $employment = $request->input('current_employment');

        if (! is_array($employment) || app(CompanyScopeResolver::class)->userCanViewAllCompanies($request->user())) {
            return;
        }

        $this->ensurePayloadInCompanyScope($request, $employment);
    }

    /**
     * Perusahaan aktif untuk penulisan custom field. Employee tidak punya kolom `company_id`, jadi
     * perusahaan diambil dari konteks request saja (bukan dari `current_employment.company_id`, yang
     * dikendalikan klien). Tanpa perusahaan, penulisan custom field ditolak 403 seperti resolver lain.
     */
    private function customFieldCompanyId(Request $request): int
    {
        return app(CompanyScopeResolver::class)->resolve($request)
            ?? throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\AssetMaintenances\GenerateScheduledAssetMaintenancesAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\AssetMaintenanceSchedules\GenerateAssetMaintenanceScheduleRequest;
use App\Http\Requests\AssetMaintenanceSchedules\IndexAssetMaintenanceScheduleRequest;
use App\Http\Requests\AssetMaintenanceSchedules\StoreAssetMaintenanceScheduleRequest;
use App\Http\Requests\AssetMaintenanceSchedules\UpdateAssetMaintenanceScheduleRequest;
use App\Http\Resources\AssetMaintenances\AssetMaintenanceResource;
use App\Http\Resources\AssetMaintenanceSchedules\AssetMaintenanceScheduleResource;
use App\Models\Asset;
use App\Models\AssetMaintenanceSchedule;
use App\Models\Employee;
use App\Support\Company\CompanyQueryScope;
use App\Support\Company\EmployeeCompanyQueryScope;
use App\Support\Validation\StrictPositiveInt;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Preventive asset maintenance schedules (#2293).
 * Foreign company and branch records return 404. Foreign write references return 403 via ResolvesCompanyScope.
 */
class AssetMaintenanceScheduleController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as protected companyScopeMiddleware;
    }

    /** @var list<string> */
    private const RELATIONS = [
        'asset:id,ulid,asset_code,name',
        'branch:id,name',
        'assignedToEmployee:id,employee_id,name',
        'createdBy:id,name',
    ];

    public function index(IndexAssetMaintenanceScheduleRequest $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);

        $query = AssetMaintenanceSchedule::query()
            ->with(self::RELATIONS);

        CompanyQueryScope::apply($query, $companyId);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        if ($request->filled('search')) {
            $like = '%' . addcslashes($request->string('search')->toString(), '%_\\') . '%';
            $query->where(function (Builder $inner) use ($like): void {
                $inner->where('title', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('asset', fn (Builder $assetQuery) => $assetQuery
                        ->where('name', 'like', $like)
                        ->orWhere('asset_code', 'like', $like));
            });
        }

        foreach (['asset_id', 'maintenance_type', 'frequency'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('due_state')) {
            $today = now()->toDateString();
            match ($request->string('due_state')->toString()) {
                'due' => $query->where('is_active', true)->whereDate('next_due_date', '<=', $today),
                'upcoming' => $query->where('is_active', true)->whereDate('next_due_date', '>', $today),
                'inactive' => $query->where('is_active', false),
                default => null,
            };
        }

        $sortBy = $request->input('sort_by', 'next_due_date');
        $sortDirection = $request->input('sort_direction', 'asc') === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sortBy, $sortDirection)->orderBy('id', 'asc');

        $perPage = min(100, max(1, (int) $request->input('per_page', 15)));

        return AssetMaintenanceScheduleResource::collection($query->paginate($perPage))->response();
    }

    public function store(StoreAssetMaintenanceScheduleRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->stampActiveCompany($request, $data);

        $asset = Asset::query()->findOrFail($data['asset_id']);
        $this->abortUnlessBranchInScope($asset->branch_id);

        $data['branch_id'] = $asset->branch_id;
        $data['is_active'] = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
        $data['interval_days'] = $data['frequency'] === AssetMaintenanceSchedule::FREQUENCY_CUSTOM_DAYS
            ? (int) $data['interval_days']
            : null;
        $data['created_by_user_id'] = Auth::id();

        $schedule = AssetMaintenanceSchedule::query()->create($data);

        return response()->json([
            'message' => __('asset_maintenance_schedule.toast.created'),
            'data' => new AssetMaintenanceScheduleResource($schedule->load(self::RELATIONS)),
        ], 201);
    }

    public function show(AssetMaintenanceSchedule $schedule): JsonResponse
    {
        $this->abortUnlessBranchInScope($schedule->branch_id);

        return response()->json([
            'data' => new AssetMaintenanceScheduleResource($schedule->load(self::RELATIONS)),
        ]);
    }

    public function update(
        UpdateAssetMaintenanceScheduleRequest $request,
        AssetMaintenanceSchedule $schedule,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($schedule->branch_id);

        $data = $request->validated();

        if (array_key_exists('asset_id', $data)) {
            $asset = Asset::query()->findOrFail($data['asset_id']);
            $this->abortUnlessBranchInScope($asset->branch_id);
            $data['branch_id'] = $asset->branch_id;
        }

        $effectiveFrequency = $data['frequency'] ?? $schedule->frequency;

        if ($effectiveFrequency !== AssetMaintenanceSchedule::FREQUENCY_CUSTOM_DAYS) {
            $data['interval_days'] = null;
        } elseif (array_key_exists('interval_days', $data) && $data['interval_days'] !== null) {
            $data['interval_days'] = (int) $data['interval_days'];
        }

        $schedule->update($data);

        return response()->json([
            'message' => __('asset_maintenance_schedule.toast.updated'),
            'data' => new AssetMaintenanceScheduleResource($schedule->refresh()->load(self::RELATIONS)),
        ]);
    }

    public function destroy(AssetMaintenanceSchedule $schedule): JsonResponse
    {
        $this->abortUnlessBranchInScope($schedule->branch_id);

        $schedule->delete();

        return response()->json([
            'message' => __('asset_maintenance_schedule.toast.deleted'),
        ]);
    }

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->companyScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->ensureAssigneeInBranchScope($request);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    /**
     * Scoped asset options for the schedule form so operators do not need separate `asset` permission.
     */
    public function assets(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $search = $request->query('search');
        $id = $request->query('id');

        $query = Asset::query();
        CompanyQueryScope::apply($query, $companyId);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        if (is_string($id) && ctype_digit($id)) {
            $query->whereKey((int) $id);
        }

        if (is_string($search) && $search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(fn (Builder $inner) => $inner
                ->where('asset_code', 'like', $like)
                ->orWhere('name', 'like', $like));
        }

        $assets = $query->orderBy('asset_code')->orderBy('id')->limit(100)->get(['id', 'ulid', 'asset_code', 'name', 'branch_id']);

        return response()->json([
            'data' => $assets->map(fn (Asset $asset): array => $asset->only(['id', 'ulid', 'asset_code', 'name', 'branch_id'])),
        ]);
    }

    /**
     * Scoped employee options for assignee selection so operators do not need separate `employee` permission.
     */
    public function employees(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $search = $request->query('search');
        $id = $request->query('id');

        $query = Employee::query();
        EmployeeCompanyQueryScope::apply($query, $companyId, $branchId);

        if (is_string($id) && ctype_digit($id)) {
            $query->whereKey((int) $id);
        }

        if (is_string($search) && $search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $query->whereAny(['employee_id', 'name'], 'like', $like);
        }

        $employees = $query->orderBy('name')->orderBy('id')->limit(100)->get(['id', 'employee_id', 'name']);

        return response()->json([
            'data' => $employees->map(fn (Employee $employee): array => $employee->only(['id', 'employee_id', 'name'])),
        ]);
    }

    public function generate(
        GenerateAssetMaintenanceScheduleRequest $request,
        AssetMaintenanceSchedule $schedule,
        GenerateScheduledAssetMaintenancesAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($schedule->branch_id);

        $asOfDate = $request->filled('date')
            ? CarbonImmutable::createFromFormat('!Y-m-d', $request->string('date')->toString()) ?: CarbonImmutable::today()
            : CarbonImmutable::today();

        $result = $action->generateForSchedule($schedule, $asOfDate);

        if ($result['outcome'] !== 'generated' || $result['maintenance'] === null) {
            throw match ($result['outcome']) {
                GenerateScheduledAssetMaintenancesAction::REASON_INACTIVE => ApiErrorException::translated(
                    422,
                    'asset_maintenance_schedule.inactive',
                    'asset_maintenance_schedule.error.inactive',
                ),
                GenerateScheduledAssetMaintenancesAction::REASON_ALREADY_GENERATED => ApiErrorException::translated(
                    422,
                    'asset_maintenance_schedule.already_generated',
                    'asset_maintenance_schedule.error.already_generated',
                ),
                GenerateScheduledAssetMaintenancesAction::REASON_ASSET_UNAVAILABLE => ApiErrorException::translated(
                    422,
                    'asset_maintenance_schedule.asset_unavailable',
                    'asset_maintenance_schedule.error.asset_unavailable',
                ),
                default => ApiErrorException::translated(
                    422,
                    'asset_maintenance_schedule.not_due',
                    'asset_maintenance_schedule.error.not_due',
                ),
            };
        }

        return response()->json([
            'message' => __('asset_maintenance_schedule.toast.generated'),
            'data' => new AssetMaintenanceResource($result['maintenance']->load(['asset', 'supplier', 'createdBy'])),
            'schedule' => new AssetMaintenanceScheduleResource($result['schedule']->load(self::RELATIONS)),
        ], 201);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    protected function payloadReferences(): array
    {
        return [
            'asset_id' => Asset::class,
            'assigned_to_employee_id' => Employee::class,
        ];
    }

    private function ensureAssigneeInBranchScope(Request $request): void
    {
        $employeeId = StrictPositiveInt::coerce($request->input('assigned_to_employee_id'));
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($employeeId === null || $allowedBranchId === null) {
            return;
        }

        $employee = Employee::query()
            ->with('currentEmployment:id,employee_id,branch_id')
            ->find($employeeId);

        if ($employee === null) {
            return;
        }

        $employeeBranchId = $employee->currentEmployment?->branch_id;

        if ($employeeBranchId === null || (int) $employeeBranchId !== $allowedBranchId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }
}

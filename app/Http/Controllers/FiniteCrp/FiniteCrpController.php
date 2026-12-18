<?php

namespace App\Http\Controllers\FiniteCrp;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\WorkCenterScheduledOperation;
use App\Models\WorkCenterScheduleRun;
use App\Services\FiniteCrp\FiniteCapacitySchedulerService;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * REST API Finite Capacity Scheduling / CRP (T9B-PR1, #1676). Route key `ulid`.
 *
 * Terlingkup ke perusahaan aktif dan cabang operator. Simulasi membuat run `simulated`;
 * apply memperbarui tanggal rencana perintah produksi draft/released tanpa menyentuh routing master
 * maupun jurnal GL.
 */
class FiniteCrpController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', 'in:simulated,applied'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer'],
        ]);

        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $perPage = max(1, min(100, (int) $request->integer('per_page', 15)));

        $runs = WorkCenterScheduleRun::query()
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->with('branch:id,name')
            ->withCount('operations')
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when(
                is_string($request->query('status')) && $request->query('status') !== '',
                fn (Builder $query) => $query->where('status', $request->query('status')),
            )
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($runs->items())
                ->map(fn (WorkCenterScheduleRun $run): array => $this->runPayload($run))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $runs->currentPage(),
                'last_page' => $runs->lastPage(),
                'per_page' => $runs->perPage(),
                'total' => $runs->total(),
            ],
        ]);
    }

    public function simulate(Request $request, FiniteCapacitySchedulerService $service): JsonResponse
    {
        $validated = $request->validate([
            'horizon_start_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'horizon_end_date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:horizon_start_date'],
            'dispatch_rule' => ['bail', 'nullable', 'in:edd'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'statuses' => ['bail', 'nullable', 'array', 'min:1'],
            'statuses.*' => ['bail', 'string', 'in:draft,released,in_progress'],
        ]);

        $companyId = $this->activeCompanyId($request);
        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $branchId = $this->resolveBranchScope($requestedBranchId);

        $run = $service->simulate(
            $companyId,
            $branchId,
            (string) $validated['horizon_start_date'],
            (string) $validated['horizon_end_date'],
            (string) ($validated['dispatch_rule'] ?? WorkCenterScheduleRun::DISPATCH_RULE_EDD),
            $validated['statuses'] ?? FiniteCapacitySchedulerService::DEFAULT_STATUSES,
            Auth::id(),
        );

        return response()->json(['data' => $this->runPayload($run)], 201);
    }

    public function show(Request $request, WorkCenterScheduleRun $workCenterScheduleRun): JsonResponse
    {
        $this->ensureRunInScope($request, $workCenterScheduleRun);

        $run = $workCenterScheduleRun->load('branch:id,name');

        $operations = $run->operations()
            ->with([
                'workCenter:id,ulid,code,name',
                'productionOrder:id,ulid,order_number',
            ])
            ->orderBy('scheduled_date')
            ->orderBy('work_center_id')
            ->orderBy('production_order_id')
            ->orderBy('operation_sequence')
            ->orderBy('segment_index')
            ->orderBy('id')
            ->get();

        $operationRows = [];
        $dailyGroups = [];

        foreach ($operations as $operation) {
            /** @var WorkCenterScheduledOperation $operation */
            $date = $operation->scheduled_date instanceof Carbon
                ? $operation->scheduled_date->toDateString()
                : (string) $operation->scheduled_date;
            $workCenter = $operation->workCenter;
            $productionOrder = $operation->productionOrder;

            $operationRows[] = [
                'id' => $operation->id,
                'ulid' => $operation->ulid,
                'work_center_id' => $operation->work_center_id,
                'work_center_ulid' => $workCenter?->ulid,
                'work_center_code' => $workCenter?->code,
                'work_center_name' => $workCenter?->name,
                'production_order_id' => $operation->production_order_id,
                'production_order_ulid' => $productionOrder?->ulid,
                'order_number' => $productionOrder?->order_number,
                'bom_routing_operation_id' => $operation->bom_routing_operation_id,
                'operation_sequence' => $operation->operation_sequence,
                'segment_index' => $operation->segment_index,
                'scheduled_date' => $date,
                'allocated_minutes' => (string) $operation->allocated_minutes,
                'work_center_daily_capacity_minutes' => (string) $operation->work_center_daily_capacity_minutes,
                'daily_utilization_pct' => (string) $operation->daily_utilization_pct,
            ];

            $key = $operation->work_center_id . '|' . $date;

            if (! isset($dailyGroups[$key])) {
                $dailyGroups[$key] = [
                    'work_center_id' => $operation->work_center_id,
                    'work_center_ulid' => $workCenter?->ulid,
                    'work_center_code' => $workCenter?->code,
                    'work_center_name' => $workCenter?->name,
                    'scheduled_date' => $date,
                    'allocated_minutes' => '0.00',
                    'work_center_daily_capacity_minutes' => (string) $operation->work_center_daily_capacity_minutes,
                ];
            }

            $dailyGroups[$key]['allocated_minutes'] = bcadd(
                (string) $dailyGroups[$key]['allocated_minutes'],
                (string) $operation->allocated_minutes,
                8,
            );
        }

        $dailyUtilization = [];

        foreach ($dailyGroups as $group) {
            $allocatedMinutes = BcMath::round((string) $group['allocated_minutes'], 2);
            $capacityMinutes = (string) $group['work_center_daily_capacity_minutes'];
            $utilizationPct = bccomp($capacityMinutes, '0.00', 2) === 1
                ? BcMath::round(bcmul(bcdiv($allocatedMinutes, $capacityMinutes, 8), '100', 8), 2)
                : '0.00';

            $group['allocated_minutes'] = $allocatedMinutes;
            $group['utilization_pct'] = $utilizationPct;
            $dailyUtilization[] = $group;
        }

        usort(
            $dailyUtilization,
            fn (array $left, array $right): int => [
                $left['scheduled_date'],
                $left['work_center_id'],
            ] <=> [
                $right['scheduled_date'],
                $right['work_center_id'],
            ],
        );

        return response()->json([
            'data' => [
                ...$this->runPayload($run),
                'operations' => $operationRows,
                'daily_utilization' => $dailyUtilization,
            ],
        ]);
    }

    public function apply(
        Request $request,
        WorkCenterScheduleRun $workCenterScheduleRun,
        FiniteCapacitySchedulerService $service,
    ): JsonResponse {
        $this->ensureRunInScope($request, $workCenterScheduleRun);

        $run = $service->apply($workCenterScheduleRun, Auth::id());

        return response()->json(['data' => $this->runPayload($run)]);
    }

    public function destroy(Request $request, WorkCenterScheduleRun $workCenterScheduleRun): JsonResponse
    {
        $this->ensureRunInScope($request, $workCenterScheduleRun);

        if ($workCenterScheduleRun->status === WorkCenterScheduleRun::STATUS_APPLIED) {
            throw ApiErrorException::translated(422, 'finite_crp.run_already_applied', 'finite_crp.run_already_applied');
        }

        return $this->destroyModel($workCenterScheduleRun);
    }

    /**
     * Sembunyikan keberadaan record perusahaan lain (404) alih-alih 403 (anti-oracle lintas perusahaan).
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensureRunInScope(Request $request, WorkCenterScheduleRun $run): void
    {
        $this->abortUnlessCompanyInScope($request, (int) $run->company_id);
        $this->abortUnlessBranchInScope($run->branch_id !== null ? (int) $run->branch_id : null);
    }

    /**
     * @return array<string, mixed>
     */
    private function runPayload(WorkCenterScheduleRun $run): array
    {
        $payload = [
            'id' => $run->id,
            'ulid' => $run->ulid,
            'company_id' => $run->company_id,
            'branch_id' => $run->branch_id,
            'branch' => $run->relationLoaded('branch') && $run->branch !== null
                ? $run->branch->only(['id', 'name'])
                : null,
            'run_number' => $run->run_number,
            'horizon_start_date' => $run->horizon_start_date?->toDateString(),
            'horizon_end_date' => $run->horizon_end_date?->toDateString(),
            'dispatch_rule' => $run->dispatch_rule,
            'status' => $run->status,
            'summary_json' => $run->summary_json,
            'applied_at' => $run->applied_at?->toIso8601String(),
            'created_by' => $run->created_by,
            'applied_by' => $run->applied_by,
            'created_at' => $run->created_at?->toIso8601String(),
            'updated_at' => $run->updated_at?->toIso8601String(),
        ];

        if (isset($run->operations_count)) {
            $payload['operations_count'] = (int) $run->operations_count;
        }

        return $payload;
    }
}

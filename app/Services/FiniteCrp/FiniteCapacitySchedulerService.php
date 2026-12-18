<?php

namespace App\Services\FiniteCrp;

use App\Exceptions\ApiErrorException;
use App\Models\BillOfMaterial;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\ProductionOrder;
use App\Models\WorkCenter;
use App\Models\WorkCenterScheduledOperation;
use App\Models\WorkCenterScheduleRun;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mesin Finite Capacity Scheduling / CRP (T9B-PR1, #1676).
 *
 * Melakukan forward finite loading operasi routing per work center dengan aturan EDD
 * (Earliest Due Date) dan memecah operasi panjang menjadi segmen harian. Seluruh aritmetika
 * kapasitas dan waktu memakai BCMath (tanpa float).
 */
class FiniteCapacitySchedulerService
{
    public const MAX_HORIZON_DAYS = 366;

    /**
     * @var list<string>
     */
    public const DEFAULT_STATUSES = [
        ProductionOrder::STATUS_RELEASED,
        ProductionOrder::STATUS_IN_PROGRESS,
    ];

    /**
     * @param  list<string>  $statuses
     */
    public function simulate(
        int $companyId,
        ?int $branchId,
        string $horizonStartDate,
        string $horizonEndDate,
        string $dispatchRule = WorkCenterScheduleRun::DISPATCH_RULE_EDD,
        array $statuses = self::DEFAULT_STATUSES,
        ?int $userId = null,
    ): WorkCenterScheduleRun {
        $horizonStart = Carbon::parse($horizonStartDate)->startOfDay();
        $horizonEnd = Carbon::parse($horizonEndDate)->startOfDay();

        if ($horizonEnd->lessThan($horizonStart)) {
            throw $this->horizonExceededError();
        }

        $horizonDays = (int) $horizonStart->diffInDays($horizonEnd) + 1;

        if ($horizonDays > self::MAX_HORIZON_DAYS) {
            throw $this->horizonExceededError();
        }

        $horizonLimit = $horizonStart->copy()->addDays(self::MAX_HORIZON_DAYS - 1);

        $orders = $this->activeOrders($companyId, $branchId, $statuses);
        $plans = $this->buildPlans($companyId, $orders);

        $centerIds = [];

        foreach ($plans as $plan) {
            foreach ($plan['operations'] as $operation) {
                $centerIds[(int) $operation->work_center_id] = true;
            }
        }

        $workCenters = $this->referencedWorkCenters($companyId, array_keys($centerIds));
        $centerConfig = [];

        foreach (array_keys($centerIds) as $centerId) {
            $workCenter = $workCenters[(int) $centerId] ?? null;

            if ($workCenter === null) {
                throw $this->zeroEffectiveCapacityError();
            }

            $workingDays = (int) $workCenter->working_days_per_week;
            $dailyCapacity = $this->effectiveDailyMinutes($workCenter);

            if ($workingDays <= 0 || bccomp($dailyCapacity, '0.00', 2) <= 0) {
                throw $this->zeroEffectiveCapacityError();
            }

            $centerConfig[(int) $centerId] = [
                'working_days' => $workingDays,
                'capacity' => $dailyCapacity,
                'work_center' => $workCenter,
            ];
        }

        $segments = [];
        $usedByCenterDay = [];
        $centerAllocated = [];
        $orderSummaries = [];
        $totalAllocated = '0';

        foreach ($plans as $plan) {
            $order = $plan['order'];
            $remainingQuantity = $plan['remaining_quantity'];
            $orderCursor = $horizonStart->copy();
            $orderStart = null;
            $orderEnd = null;

            foreach ($plan['operations'] as $operation) {
                $minutes = BcMath::round(bcadd(
                    $this->amount($operation->setup_minutes),
                    bcmul($this->amount($operation->run_minutes_per_unit), $remainingQuantity, 8),
                    8,
                ), 2);

                if (bccomp($minutes, '0.00', 2) !== 1) {
                    continue;
                }

                $centerId = (int) $operation->work_center_id;

                if (! array_key_exists($centerId, $centerConfig)) {
                    throw $this->zeroEffectiveCapacityError();
                }

                $config = $centerConfig[$centerId];
                $remainingMinutes = $minutes;
                $cursor = $orderCursor->copy();
                $segmentIndex = 1;
                $lastScheduledDate = null;

                while (bccomp($remainingMinutes, '0.00', 2) === 1) {
                    if ($cursor->greaterThan($horizonLimit)) {
                        throw $this->horizonExceededError();
                    }

                    if ($cursor->isoWeekday() > $config['working_days']) {
                        $cursor->addDay();

                        continue;
                    }

                    $dayKey = $cursor->toDateString();
                    $usedKey = $centerId . '|' . $dayKey;
                    $usedMinutes = $usedByCenterDay[$usedKey] ?? '0.00';
                    $freeMinutes = bcsub($config['capacity'], $usedMinutes, 2);

                    if (bccomp($freeMinutes, '0.00', 2) !== 1) {
                        $cursor->addDay();

                        continue;
                    }

                    $allocatedMinutes = bccomp($remainingMinutes, $freeMinutes, 2) <= 0
                        ? $remainingMinutes
                        : $freeMinutes;
                    $allocatedMinutes = BcMath::round($allocatedMinutes, 2);
                    $newUsedMinutes = bcadd($usedMinutes, $allocatedMinutes, 2);
                    $utilizationPct = BcMath::round(
                        bcmul(bcdiv($newUsedMinutes, $config['capacity'], 8), '100', 8),
                        2,
                    );

                    $segments[] = [
                        'company_id' => $companyId,
                        'work_center_id' => $centerId,
                        'production_order_id' => (int) $order->id,
                        'bom_routing_operation_id' => (int) $operation->id,
                        'operation_sequence' => (int) $operation->sequence,
                        'segment_index' => $segmentIndex,
                        'scheduled_date' => $dayKey,
                        'allocated_minutes' => $allocatedMinutes,
                        'work_center_daily_capacity_minutes' => $config['capacity'],
                        'daily_utilization_pct' => $utilizationPct,
                    ];

                    $usedByCenterDay[$usedKey] = $newUsedMinutes;
                    $centerAllocated[$centerId] = bcadd($centerAllocated[$centerId] ?? '0', $allocatedMinutes, 8);
                    $totalAllocated = bcadd($totalAllocated, $allocatedMinutes, 8);
                    $remainingMinutes = bcsub($remainingMinutes, $allocatedMinutes, 2);
                    $lastScheduledDate = $dayKey;

                    if ($orderStart === null || strcmp($dayKey, $orderStart) < 0) {
                        $orderStart = $dayKey;
                    }

                    if ($orderEnd === null || strcmp($dayKey, $orderEnd) > 0) {
                        $orderEnd = $dayKey;
                    }

                    $segmentIndex++;

                    if (bccomp($remainingMinutes, '0.00', 2) === 1) {
                        $cursor->addDay();
                    }
                }

                if ($lastScheduledDate !== null) {
                    $orderCursor = Carbon::parse($lastScheduledDate)->startOfDay();
                }
            }

            if ($orderStart !== null && $orderEnd !== null) {
                $orderSummaries[] = [
                    'production_order_id' => (int) $order->id,
                    'production_order_ulid' => (string) $order->ulid,
                    'order_number' => (string) $order->order_number,
                    'planned_start_date' => $orderStart,
                    'planned_end_date' => $orderEnd,
                ];
            }
        }

        $workCenterSummaries = [];

        foreach ($centerAllocated as $centerId => $allocated) {
            $workCenter = $centerConfig[$centerId]['work_center'];
            $workCenterSummaries[] = [
                'work_center_id' => (int) $centerId,
                'work_center_ulid' => (string) $workCenter->ulid,
                'code' => (string) $workCenter->code,
                'name' => (string) $workCenter->name,
                'daily_capacity_minutes' => $centerConfig[$centerId]['capacity'],
                'total_allocated_minutes' => BcMath::round($allocated, 2),
            ];
        }

        $summary = [
            'horizon_start_date' => $horizonStart->toDateString(),
            'horizon_end_date' => $horizonEnd->toDateString(),
            'dispatch_rule' => $dispatchRule,
            'total_orders' => count($orderSummaries),
            'total_segments' => count($segments),
            'total_allocated_minutes' => BcMath::round($totalAllocated, 2),
            'work_centers' => $workCenterSummaries,
            'orders' => $orderSummaries,
        ];

        $runNumber = 'WCS-' . $horizonStart->format('Ymd') . '-' . strtoupper(substr((string) Str::ulid(), -8));

        return DB::transaction(function () use (
            $companyId,
            $branchId,
            $runNumber,
            $horizonStart,
            $horizonEnd,
            $dispatchRule,
            $summary,
            $segments,
            $userId,
        ): WorkCenterScheduleRun {
            $run = WorkCenterScheduleRun::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'run_number' => $runNumber,
                'horizon_start_date' => $horizonStart->toDateString(),
                'horizon_end_date' => $horizonEnd->toDateString(),
                'dispatch_rule' => $dispatchRule,
                'status' => WorkCenterScheduleRun::STATUS_SIMULATED,
                'summary_json' => $summary,
                'created_by' => $userId,
            ]);

            if ($segments !== []) {
                $run->operations()->createMany($segments);
            }

            return $run->refresh();
        });
    }

    public function apply(WorkCenterScheduleRun $run, ?int $userId): WorkCenterScheduleRun
    {
        if ($run->status === WorkCenterScheduleRun::STATUS_APPLIED) {
            throw $this->runAlreadyAppliedError();
        }

        return DB::transaction(function () use ($run, $userId): WorkCenterScheduleRun {
            $lockedRun = WorkCenterScheduleRun::query()
                ->whereKey($run->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRun->status === WorkCenterScheduleRun::STATUS_APPLIED) {
                throw $this->runAlreadyAppliedError();
            }

            $lockedRun->update([
                'status' => WorkCenterScheduleRun::STATUS_APPLIED,
                'applied_at' => now(),
                'applied_by' => $userId,
            ]);

            $operations = WorkCenterScheduledOperation::query()
                ->where('schedule_run_id', $lockedRun->id)
                ->get(['production_order_id', 'scheduled_date']);

            $datesByOrder = [];

            foreach ($operations as $operation) {
                $orderId = (int) $operation->production_order_id;
                $date = $operation->scheduled_date instanceof Carbon
                    ? $operation->scheduled_date->toDateString()
                    : (string) $operation->scheduled_date;

                if (! isset($datesByOrder[$orderId])) {
                    $datesByOrder[$orderId] = ['min' => $date, 'max' => $date];

                    continue;
                }

                if (strcmp($date, $datesByOrder[$orderId]['min']) < 0) {
                    $datesByOrder[$orderId]['min'] = $date;
                }

                if (strcmp($date, $datesByOrder[$orderId]['max']) > 0) {
                    $datesByOrder[$orderId]['max'] = $date;
                }
            }

            foreach ($datesByOrder as $orderId => $range) {
                ProductionOrder::query()
                    ->whereKey($orderId)
                    ->whereIn('status', [ProductionOrder::STATUS_DRAFT, ProductionOrder::STATUS_RELEASED])
                    ->update([
                        'planned_start_date' => $range['min'],
                        'planned_end_date' => $range['max'],
                    ]);
            }

            return $lockedRun->refresh();
        });
    }

    /**
     * @param  list<string>  $statuses
     * @return list<ProductionOrder>
     */
    private function activeOrders(int $companyId, ?int $branchId, array $statuses): array
    {
        return ProductionOrder::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereIn('status', $statuses)
            ->whereNotNull('bom_version_id')
            ->orderByRaw('CASE WHEN planned_end_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('planned_end_date')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * @param  list<ProductionOrder>  $orders
     * @return list<array{order: ProductionOrder, remaining_quantity: string, operations: list<BomRoutingOperation>}>
     */
    private function buildPlans(int $companyId, array $orders): array
    {
        if ($orders === []) {
            return [];
        }

        $versionIds = [];

        foreach ($orders as $order) {
            $versionIds[(int) $order->bom_version_id] = true;
        }

        $lines = BillOfMaterial::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->whereIn('bom_version_id', array_keys($versionIds))
            ->orderBy('id')
            ->get(['id', 'bom_version_id']);

        if ($lines->isEmpty()) {
            return [];
        }

        $routings = BomRouting::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->whereIn('bill_of_material_id', $lines->pluck('id')->all())
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get(['id', 'bill_of_material_id']);

        if ($routings->isEmpty()) {
            return [];
        }

        $versionByLine = $lines->pluck('bom_version_id', 'id');
        $routingIdsByVersion = [];

        foreach ($routings as $routing) {
            $versionId = (int) $versionByLine->get((int) $routing->bill_of_material_id);
            $routingIdsByVersion[$versionId][] = (int) $routing->id;
        }

        $routingIds = [];

        foreach ($routingIdsByVersion as $ids) {
            foreach ($ids as $id) {
                $routingIds[$id] = true;
            }
        }

        $operationsByRouting = [];

        if ($routingIds !== []) {
            $operations = BomRoutingOperation::query()
                ->whereIn('bom_routing_id', array_keys($routingIds))
                ->orderBy('sequence')
                ->orderBy('id')
                ->get();

            foreach ($operations as $operation) {
                $operationsByRouting[(int) $operation->bom_routing_id][] = $operation;
            }
        }

        $plans = [];

        foreach ($orders as $order) {
            $remainingQuantity = bcsub(
                $this->amount($order->quantity),
                $this->amount($order->quantity_completed),
                4,
            );

            if (bccomp($remainingQuantity, '0', 4) !== 1) {
                continue;
            }

            $orderOperations = [];

            foreach ($routingIdsByVersion[(int) $order->bom_version_id] ?? [] as $routingId) {
                foreach ($operationsByRouting[$routingId] ?? [] as $operation) {
                    $orderOperations[] = $operation;
                }
            }

            if ($orderOperations === []) {
                continue;
            }

            usort(
                $orderOperations,
                fn (BomRoutingOperation $left, BomRoutingOperation $right): int => [
                    (int) $left->sequence,
                    (int) $left->id,
                ] <=> [
                    (int) $right->sequence,
                    (int) $right->id,
                ],
            );

            $plans[] = [
                'order' => $order,
                'remaining_quantity' => $remainingQuantity,
                'operations' => $orderOperations,
            ];
        }

        return $plans;
    }

    /**
     * @param  list<int>  $centerIds
     * @return array<int, WorkCenter>
     */
    private function referencedWorkCenters(int $companyId, array $centerIds): array
    {
        if ($centerIds === []) {
            return [];
        }

        return WorkCenter::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->whereIn('id', $centerIds)
            ->where('is_active', true)
            ->get()
            ->keyBy('id')
            ->all();
    }

    private function effectiveDailyMinutes(WorkCenter $workCenter): string
    {
        $hours = $this->amount($workCenter->capacity_hours_per_day);
        $efficiency = $this->amount($workCenter->efficiency_pct);
        $raw = bcmul(bcmul($hours, '60', 8), bcdiv($efficiency, '100', 8), 8);

        return BcMath::round($raw, 2);
    }

    private function amount(mixed $value): string
    {
        if ($value === null) {
            return '0';
        }

        $value = trim((string) $value);

        return $value === '' ? '0' : $value;
    }

    private function zeroEffectiveCapacityError(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'finite_crp.zero_effective_capacity',
            'finite_crp.zero_effective_capacity',
        );
    }

    private function horizonExceededError(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'finite_crp.horizon_exceeded',
            'finite_crp.horizon_exceeded',
        );
    }

    private function runAlreadyAppliedError(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'finite_crp.run_already_applied',
            'finite_crp.run_already_applied',
        );
    }
}

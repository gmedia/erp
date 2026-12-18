<?php

use App\Models\BillOfMaterial;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\Company;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Models\WorkCenter;
use App\Models\WorkCenterScheduledOperation;
use App\Models\WorkCenterScheduleRun;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data demo penjadwalan kapasitas terbatas (T9B-PR2, #1680).
 *
 * Membuat dua run pada perusahaan utama: satu berstatus simulated dan satu applied.
 * Seluruh segmen merujuk pusat kerja, perintah produksi, dan operasi routing yang
 * sudah tersedia. Bila data induk belum ada, seeder berhenti tanpa menulis baris.
 * Idempoten lewat kunci (company_id, run_number) dan kunci segmen harian.
 */
return new class extends Seeder
{
    /**
     * @var list<array{run_number: string, horizon_start_date: string, horizon_end_date: string, status: string, applied_at: string|null}>
     */
    private const RUNS = [
        [
            'run_number' => 'WCS-20260302-CRP001',
            'horizon_start_date' => '2026-03-02',
            'horizon_end_date' => '2026-03-06',
            'status' => WorkCenterScheduleRun::STATUS_SIMULATED,
            'applied_at' => null,
        ],
        [
            'run_number' => 'WCS-20260309-CRP002',
            'horizon_start_date' => '2026-03-09',
            'horizon_end_date' => '2026-03-13',
            'status' => WorkCenterScheduleRun::STATUS_APPLIED,
            'applied_at' => '2026-03-09 08:30:00',
        ],
    ];

    public function run(): void
    {
        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first();

        if ($company === null) {
            return;
        }

        $userId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');

        $plans = $this->plans((int) $company->id);

        if ($plans === []) {
            return;
        }

        DB::transaction(function () use ($company, $plans, $userId): void {
            foreach (self::RUNS as $definition) {
                $this->seedRun($company, $plans, $definition, $userId);
            }
        });
    }

    /**
     * @param  list<array{order: ProductionOrder, remaining_quantity: string, operations: list<BomRoutingOperation>}>  $plans
     * @param  array{run_number: string, horizon_start_date: string, horizon_end_date: string, status: string, applied_at: string|null}  $definition
     */
    private function seedRun(Company $company, array $plans, array $definition, ?int $userId): void
    {
        [$segments, $summary] = $this->schedule(
            (int) $company->id,
            $plans,
            $definition['horizon_start_date'],
            $definition['horizon_end_date'],
        );

        $run = WorkCenterScheduleRun::query()->updateOrCreate(
            ['company_id' => $company->id, 'run_number' => $definition['run_number']],
            [
                'branch_id' => $this->commonBranchId($plans),
                'horizon_start_date' => $definition['horizon_start_date'],
                'horizon_end_date' => $definition['horizon_end_date'],
                'dispatch_rule' => WorkCenterScheduleRun::DISPATCH_RULE_EDD,
                'status' => $definition['status'],
                'summary_json' => $summary,
                'applied_at' => $definition['applied_at'] !== null
                    ? Carbon::parse($definition['applied_at'])
                    : null,
                'created_by' => $userId,
                'applied_by' => $definition['status'] === WorkCenterScheduleRun::STATUS_APPLIED
                    ? $userId
                    : null,
            ],
        );

        $desired = [];

        foreach ($segments as $segment) {
            $desired[$this->segmentKey($segment)] = true;

            WorkCenterScheduledOperation::query()->updateOrCreate(
                [
                    'schedule_run_id' => $run->id,
                    'work_center_id' => $segment['work_center_id'],
                    'production_order_id' => $segment['production_order_id'],
                    'bom_routing_operation_id' => $segment['bom_routing_operation_id'],
                    'operation_sequence' => $segment['operation_sequence'],
                    'segment_index' => $segment['segment_index'],
                    'scheduled_date' => $segment['scheduled_date'],
                ],
                [
                    'company_id' => $company->id,
                    'allocated_minutes' => $segment['allocated_minutes'],
                    'work_center_daily_capacity_minutes' => $segment['work_center_daily_capacity_minutes'],
                    'daily_utilization_pct' => $segment['daily_utilization_pct'],
                ],
            );
        }

        foreach (WorkCenterScheduledOperation::query()->where('schedule_run_id', $run->id)->get() as $existing) {
            $key = implode(':', [
                $existing->work_center_id,
                $existing->production_order_id,
                $existing->bom_routing_operation_id,
                $existing->operation_sequence,
                $existing->segment_index,
                $existing->scheduled_date instanceof Carbon
                    ? $existing->scheduled_date->format('Y-m-d')
                    : (string) $existing->scheduled_date,
            ]);

            if (! isset($desired[$key])) {
                $existing->delete();
            }
        }
    }

    /**
     * @param  array{work_center_id: int, production_order_id: int, bom_routing_operation_id: int, operation_sequence: int, segment_index: int, scheduled_date: string}  $segment
     */
    private function segmentKey(array $segment): string
    {
        return implode(':', [
            $segment['work_center_id'],
            $segment['production_order_id'],
            $segment['bom_routing_operation_id'],
            $segment['operation_sequence'],
            $segment['segment_index'],
            $segment['scheduled_date'],
        ]);
    }

    /**
     * @param  list<array{order: ProductionOrder, remaining_quantity: string, operations: list<BomRoutingOperation>}>  $plans
     */
    private function commonBranchId(array $plans): ?int
    {
        $branchIds = [];

        foreach ($plans as $plan) {
            $branchId = $plan['order']->branch_id;

            if ($branchId !== null) {
                $branchIds[(int) $branchId] = true;
            }
        }

        return count($branchIds) === 1 ? (int) array_key_first($branchIds) : null;
    }

    /**
     * @return list<array{order: ProductionOrder, remaining_quantity: string, operations: list<BomRoutingOperation>}>
     */
    private function plans(int $companyId): array
    {
        $orders = ProductionOrder::query()
            ->where('company_id', $companyId)
            ->whereIn('status', [
                ProductionOrder::STATUS_DRAFT,
                ProductionOrder::STATUS_RELEASED,
                ProductionOrder::STATUS_IN_PROGRESS,
            ])
            ->whereNotNull('bom_version_id')
            ->orderByRaw('CASE WHEN planned_end_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('planned_end_date')
            ->orderBy('id')
            ->get();

        if ($orders->isEmpty()) {
            return [];
        }

        $centers = WorkCenter::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $plans = [];

        foreach ($orders as $order) {
            $remaining = bcsub((string) $order->quantity, (string) $order->quantity_completed, 4);

            if (bccomp($remaining, '0', 4) !== 1) {
                continue;
            }

            $lineIds = BillOfMaterial::query()
                ->where('company_id', $companyId)
                ->where('bom_version_id', $order->bom_version_id)
                ->orderBy('id')
                ->pluck('id')
                ->all();

            if ($lineIds === []) {
                continue;
            }

            $routingIds = BomRouting::query()
                ->where('company_id', $companyId)
                ->whereIn('bill_of_material_id', $lineIds)
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->pluck('id')
                ->all();

            if ($routingIds === []) {
                continue;
            }

            $operations = BomRoutingOperation::query()
                ->whereIn('bom_routing_id', $routingIds)
                ->orderBy('sequence')
                ->orderBy('id')
                ->get()
                ->filter(fn (BomRoutingOperation $operation): bool => $centers->has((int) $operation->work_center_id))
                ->values()
                ->all();

            if ($operations === []) {
                continue;
            }

            $plans[] = [
                'order' => $order,
                'remaining_quantity' => $remaining,
                'operations' => $operations,
            ];

            if (count($plans) >= 4) {
                break;
            }
        }

        return $plans;
    }

    /**
     * @param  list<array{order: ProductionOrder, remaining_quantity: string, operations: list<BomRoutingOperation>}>  $plans
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function schedule(int $companyId, array $plans, string $startDate, string $endDate): array
    {
        $horizonStart = Carbon::parse($startDate)->startOfDay();
        $horizonEnd = Carbon::parse($endDate)->startOfDay();

        $centerIds = [];

        foreach ($plans as $plan) {
            foreach ($plan['operations'] as $operation) {
                $centerIds[(int) $operation->work_center_id] = true;
            }
        }

        $centers = WorkCenter::query()
            ->where('company_id', $companyId)
            ->whereIn('id', array_keys($centerIds))
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $config = [];

        foreach (array_keys($centerIds) as $centerId) {
            $center = $centers->get((int) $centerId);

            if ($center === null) {
                continue;
            }

            $workingDays = (int) $center->working_days_per_week;
            $capacity = $this->effectiveDailyMinutes($center);

            if ($workingDays <= 0 || bccomp($capacity, '0.00', 2) <= 0) {
                continue;
            }

            $config[(int) $centerId] = [
                'working_days' => $workingDays,
                'capacity' => $capacity,
                'work_center' => $center,
            ];
        }

        $segments = [];
        $usedByCenterDay = [];
        $centerAllocated = [];
        $orderSummaries = [];
        $totalAllocated = '0';

        foreach ($plans as $plan) {
            $order = $plan['order'];
            $orderCursor = $horizonStart->copy();
            $orderStart = null;
            $orderEnd = null;

            foreach ($plan['operations'] as $operation) {
                $centerId = (int) $operation->work_center_id;

                if (! isset($config[$centerId])) {
                    continue;
                }

                $minutes = BcMath::round(bcadd(
                    (string) $operation->setup_minutes,
                    bcmul((string) $operation->run_minutes_per_unit, $plan['remaining_quantity'], 8),
                    8,
                ), 2);

                if (bccomp($minutes, '0.00', 2) !== 1) {
                    continue;
                }

                $centerConfig = $config[$centerId];
                $remaining = $minutes;
                $cursor = $orderCursor->copy();
                $segmentIndex = 1;
                $lastDate = null;

                while (bccomp($remaining, '0.00', 2) === 1) {
                    if ($cursor->greaterThan($horizonEnd)) {
                        break;
                    }

                    if ($cursor->isoWeekday() > $centerConfig['working_days']) {
                        $cursor->addDay();

                        continue;
                    }

                    $dayKey = $cursor->format('Y-m-d');
                    $usedKey = $centerId . '|' . $dayKey;
                    $usedMinutes = $usedByCenterDay[$usedKey] ?? '0.00';
                    $freeMinutes = bcsub($centerConfig['capacity'], $usedMinutes, 2);

                    if (bccomp($freeMinutes, '0.00', 2) !== 1) {
                        $cursor->addDay();

                        continue;
                    }

                    $allocated = bccomp($remaining, $freeMinutes, 2) <= 0
                        ? $remaining
                        : $freeMinutes;
                    $allocated = BcMath::round($allocated, 2);
                    $newUsed = bcadd($usedMinutes, $allocated, 2);
                    $utilization = BcMath::round(
                        bcmul(bcdiv($newUsed, $centerConfig['capacity'], 8), '100', 8),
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
                        'allocated_minutes' => $allocated,
                        'work_center_daily_capacity_minutes' => $centerConfig['capacity'],
                        'daily_utilization_pct' => $utilization,
                    ];

                    $usedByCenterDay[$usedKey] = $newUsed;
                    $centerAllocated[$centerId] = bcadd($centerAllocated[$centerId] ?? '0', $allocated, 8);
                    $totalAllocated = bcadd($totalAllocated, $allocated, 8);
                    $remaining = bcsub($remaining, $allocated, 2);
                    $lastDate = $dayKey;

                    if ($orderStart === null || strcmp($dayKey, $orderStart) < 0) {
                        $orderStart = $dayKey;
                    }

                    if ($orderEnd === null || strcmp($dayKey, $orderEnd) > 0) {
                        $orderEnd = $dayKey;
                    }

                    $segmentIndex++;

                    if (bccomp($remaining, '0.00', 2) === 1) {
                        $cursor->addDay();
                    }
                }

                if ($lastDate !== null) {
                    $orderCursor = Carbon::parse($lastDate)->startOfDay();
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
            $center = $config[$centerId]['work_center'];
            $workCenterSummaries[] = [
                'work_center_id' => (int) $centerId,
                'work_center_ulid' => (string) $center->ulid,
                'code' => (string) $center->code,
                'name' => (string) $center->name,
                'daily_capacity_minutes' => $config[$centerId]['capacity'],
                'total_allocated_minutes' => BcMath::round($allocated, 2),
            ];
        }

        $summary = [
            'horizon_start_date' => $horizonStart->format('Y-m-d'),
            'horizon_end_date' => $horizonEnd->format('Y-m-d'),
            'dispatch_rule' => WorkCenterScheduleRun::DISPATCH_RULE_EDD,
            'total_orders' => count($orderSummaries),
            'total_segments' => count($segments),
            'total_allocated_minutes' => BcMath::round($totalAllocated, 2),
            'work_centers' => $workCenterSummaries,
            'orders' => $orderSummaries,
        ];

        return [$segments, $summary];
    }

    private function effectiveDailyMinutes(WorkCenter $center): string
    {
        $hours = trim((string) $center->capacity_hours_per_day);
        $efficiency = trim((string) $center->efficiency_pct);

        $hours = $hours === '' ? '0' : $hours;
        $efficiency = $efficiency === '' ? '0' : $efficiency;

        return BcMath::round(
            bcmul(bcmul($hours, '60', 8), bcdiv($efficiency, '100', 8), 8),
            2,
        );
    }
};

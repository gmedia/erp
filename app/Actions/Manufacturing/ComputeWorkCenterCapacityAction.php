<?php

namespace App\Actions\Manufacturing;

use App\Models\BillOfMaterial;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\ProductionOrder;
use App\Models\WorkCenter;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Carbon;

/**
 * Mesin Capacity Requirements Planning (Track 6B, T6B-PR2, #1333).
 *
 * Membandingkan beban operasi routing dari perintah produksi aktif/terencana terhadap kapasitas
 * kalender work center pada rentang tanggal tertentu. Seluruh aritmetika memakai BCMath (tanpa float),
 * aman terhadap pembagian nol, dan dibatasi tanggal (validasi rentang di request, maksimum 366 hari).
 */
class ComputeWorkCenterCapacityAction
{
    /**
     * @return array{
     *     period: array{start_date: string, end_date: string, days: int},
     *     summary: array{total_work_centers: int, overloaded_work_centers: int, total_available_hours: string, total_planned_load_hours: string, overall_utilization_pct: string},
     *     work_centers: list<array<string, mixed>>
     * }
     */
    public function execute(?int $companyId, ?int $branchId, ?int $workCenterId, string $startDate, string $endDate): array
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();
        $days = (int) $start->diffInDays($end) + 1;

        $period = [
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'days' => $days,
        ];

        if ($companyId === null) {
            return $this->empty($period);
        }

        $workCenters = $this->workCenters($companyId, $branchId, $workCenterId);

        if ($workCenters === []) {
            return $this->empty($period);
        }

        $centersById = [];
        $loadByCenter = [];

        foreach ($workCenters as $workCenter) {
            $centersById[$workCenter->id] = $workCenter;
            $loadByCenter[$workCenter->id] = '0';
        }

        $evidence = $this->plannedLoad($companyId, $branchId, $start, $end, $centersById, $loadByCenter);

        $rows = [];
        $totalAvailable = '0';
        $totalPlanned = '0';
        $overloadedCount = 0;

        foreach ($workCenters as $workCenter) {
            $available = $this->availableHours($workCenter, $start, $end);
            $planned = BcMath::round($loadByCenter[$workCenter->id], 2);
            $utilization = bccomp($available, '0', 2) === 1
                ? BcMath::round(bcmul(bcdiv($planned, $available, 8), '100', 8), 2)
                : '0.00';
            $isOverloaded = bccomp($planned, $available, 2) === 1;
            $overload = $isOverloaded ? BcMath::round(bcsub($planned, $available, 8), 2) : '0.00';

            if ($isOverloaded) {
                $overloadedCount++;
            }

            $totalAvailable = bcadd($totalAvailable, $available, 8);
            $totalPlanned = bcadd($totalPlanned, $planned, 8);

            $rows[] = [
                'work_center_id' => $workCenter->id,
                'work_center_ulid' => $workCenter->ulid,
                'code' => $workCenter->code,
                'name' => $workCenter->name,
                'branch_id' => $workCenter->branch_id,
                'available_hours' => $available,
                'planned_load_hours' => $planned,
                'utilization_pct' => $utilization,
                'is_overloaded' => $isOverloaded,
                'overload_hours' => $overload,
                'orders' => $this->evidenceRows($evidence[$workCenter->id] ?? []),
            ];
        }

        $totalAvailable = BcMath::round($totalAvailable, 2);
        $totalPlanned = BcMath::round($totalPlanned, 2);
        $overallUtilization = bccomp($totalAvailable, '0', 2) === 1
            ? BcMath::round(bcmul(bcdiv($totalPlanned, $totalAvailable, 8), '100', 8), 2)
            : '0.00';

        return [
            'period' => $period,
            'summary' => [
                'total_work_centers' => count($rows),
                'overloaded_work_centers' => $overloadedCount,
                'total_available_hours' => $totalAvailable,
                'total_planned_load_hours' => $totalPlanned,
                'overall_utilization_pct' => $overallUtilization,
            ],
            'work_centers' => $rows,
        ];
    }

    /**
     * @return list<WorkCenter>
     */
    private function workCenters(int $companyId, ?int $branchId, ?int $workCenterId): array
    {
        return WorkCenter::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->where('is_active', true)
            ->when($branchId !== null, fn ($query) => $query->where(fn ($inner) => $inner->where('branch_id', $branchId)->orWhereNull('branch_id')))
            ->when($workCenterId !== null, fn ($query) => $query->whereKey($workCenterId))
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Akumulasi beban terencana per work center + bukti perintah produksi.
     *
     * @param  array<int, WorkCenter>  $centersById
     * @param  array<int, string>  $loadByCenter  diubah in-place (beban string BCMath)
     * @return array<int, array<int, array{ulid: string, order_number: string, hours: string}>>
     */
    private function plannedLoad(
        int $companyId,
        ?int $branchId,
        Carbon $start,
        Carbon $end,
        array $centersById,
        array &$loadByCenter,
    ): array {
        $orders = ProductionOrder::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNotIn('status', [ProductionOrder::STATUS_COMPLETED, ProductionOrder::STATUS_CANCELLED])
            ->whereNotNull('bom_version_id')
            ->whereNotNull('planned_start_date')
            ->whereDate('planned_start_date', '<=', $end)
            ->where(fn ($query) => $query->whereNull('planned_end_date')->orWhereDate('planned_end_date', '>=', $start))
            ->orderBy('id')
            ->get(['id', 'ulid', 'order_number', 'bom_version_id', 'quantity', 'quantity_completed']);

        if ($orders->isEmpty()) {
            return [];
        }

        $routingsByVersion = $this->routingsByVersion($companyId, $orders->pluck('bom_version_id')->unique()->all());
        $operationsByRouting = $this->operationsByRouting(array_values(array_unique(array_merge([], ...array_values($routingsByVersion)))));
        $evidence = [];

        foreach ($orders as $order) {
            $routingIds = $routingsByVersion[(int) $order->bom_version_id] ?? [];

            if ($routingIds === []) {
                continue;
            }

            $remaining = bcsub($this->amount($order->quantity), $this->amount($order->quantity_completed), 4);

            if (bccomp($remaining, '0', 4) !== 1) {
                continue;
            }

            // Setiap baris versi bisa punya routing sendiri; agregasikan operasi dari SEMUA routing aktif.
            foreach ($routingIds as $routingId) {
                foreach ($operationsByRouting[$routingId] ?? [] as $operation) {
                    $centerId = (int) $operation->work_center_id;

                    if (! array_key_exists($centerId, $centersById)) {
                        continue;
                    }

                    $setupHours = bcdiv($this->amount($operation->setup_minutes), '60', 8);
                    $runHours = bcdiv(bcmul($this->amount($operation->run_minutes_per_unit), $remaining, 8), '60', 8);
                    $hours = bcadd($setupHours, $runHours, 8);

                    $loadByCenter[$centerId] = bcadd($loadByCenter[$centerId], $hours, 8);
                    $evidence[$centerId][$order->id] ??= [
                        'ulid' => (string) $order->ulid,
                        'order_number' => (string) $order->order_number,
                        'hours' => '0',
                    ];
                    $evidence[$centerId][$order->id]['hours'] = bcadd($evidence[$centerId][$order->id]['hours'], $hours, 8);
                }
            }
        }

        return $evidence;
    }

    /**
     * Semua routing aktif dari SELURUH baris versi BOM; default lebih dulu, lalu id terkecil (deterministik).
     * Satu versi dapat memiliki beberapa baris komponen yang masing-masing membawa routing sendiri.
     *
     * @param  list<int>  $versionIds
     * @return array<int, list<int>> version_id => list<bom_routing_id>
     */
    private function routingsByVersion(int $companyId, array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $lines = BillOfMaterial::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->whereIn('bom_version_id', $versionIds)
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
        $routingsByVersion = [];

        foreach ($routings as $routing) {
            $versionId = (int) $versionByLine->get((int) $routing->bill_of_material_id);
            $routingsByVersion[$versionId][] = (int) $routing->id;
        }

        return $routingsByVersion;
    }

    /**
     * @param  list<int>  $routingIds
     * @return array<int, list<BomRoutingOperation>>
     */
    private function operationsByRouting(array $routingIds): array
    {
        if ($routingIds === []) {
            return [];
        }

        $grouped = [];

        foreach (BomRoutingOperation::query()->whereIn('bom_routing_id', $routingIds)->orderBy('sequence')->get() as $operation) {
            $grouped[(int) $operation->bom_routing_id][] = $operation;
        }

        return $grouped;
    }

    /**
     * Kapasitas tersedia = hari kerja * kapasitas harian * efisiensi / 100.
     */
    private function availableHours(WorkCenter $workCenter, Carbon $start, Carbon $end): string
    {
        $workingDays = (string) $this->workingDays($start, $end, (int) $workCenter->working_days_per_week);
        $capacity = $this->amount($workCenter->capacity_hours_per_day);
        $efficiency = $this->amount($workCenter->efficiency_pct);
        $ratio = bcdiv($efficiency, '100', 8);

        return BcMath::round(bcmul(bcmul($workingDays, $capacity, 8), $ratio, 8), 2);
    }

    /**
     * Jumlah hari kerja pada rentang inklusif; 5 = Senin-Jumat, 6 = Senin-Sabtu, 7 = setiap hari.
     */
    private function workingDays(Carbon $start, Carbon $end, int $workingDaysPerWeek): int
    {
        $allowed = max(0, min(7, $workingDaysPerWeek));

        if ($allowed === 0) {
            return 0;
        }

        $count = 0;

        for ($date = $start->copy(); $date->lessThanOrEqualTo($end); $date->addDay()) {
            if ($date->isoWeekday() <= $allowed) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  array<int, array{ulid: string, order_number: string, hours: string}>  $evidence
     * @return list<array{production_order_ulid: string, order_number: string, hours: string}>
     */
    private function evidenceRows(array $evidence): array
    {
        return array_values(array_map(
            fn (array $row): array => [
                'production_order_ulid' => $row['ulid'],
                'order_number' => $row['order_number'],
                'hours' => BcMath::round($row['hours'], 2),
            ],
            $evidence,
        ));
    }

    /**
     * @param  array{start_date: string, end_date: string, days: int}  $period
     * @return array<string, mixed>
     */
    private function empty(array $period): array
    {
        return [
            'period' => $period,
            'summary' => [
                'total_work_centers' => 0,
                'overloaded_work_centers' => 0,
                'total_available_hours' => '0.00',
                'total_planned_load_hours' => '0.00',
                'overall_utilization_pct' => '0.00',
            ],
            'work_centers' => [],
        ];
    }

    private function amount(mixed $value): string
    {
        if ($value === null) {
            return '0';
        }

        $value = trim((string) $value);

        return $value === '' ? '0' : $value;
    }
}

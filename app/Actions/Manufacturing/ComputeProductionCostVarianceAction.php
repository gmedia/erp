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
 * Mesin Standard-vs-Actual Production Cost Variance (Track 6B, T6B-PR7, #1345).
 *
 * Membandingkan biaya produksi standar (BOM + routing) dengan biaya aktual yang tercatat pada
 * perintah produksi untuk rentang tanggal tertentu. Seluruh aritmetika memakai BCMath (tanpa float),
 * aman terhadap pembagian nol, dan dibatasi tanggal (validasi rentang di request, maksimum 366 hari).
 *
 * Asumsi biaya aktual:
 * - Material aktual = jumlah biaya baris material yang tertaut ke `stock_movements` (hasil posting
 *   konsumsi material `production_consume`). Cadangan: `order.material_cost` bila baris tidak tertaut.
 * - Overhead aktual = `order.overhead_cost` (nilai aktual yang dicatat saat penyelesaian; default
 *   overhead standar bila pengguna tidak mengisi).
 * - Modul produksi BELUM mencatat jam/direct labor aktual secara terpisah. Karena itu labor aktual
 *   dilaporkan `0.00` dan seluruh conversion cost yang tercatat disajikan sebagai overhead
 *   (`labor_recorded = false` pada ringkasan). Hal ini didokumentasikan agar variance labor tidak
 *   disalahartikan sebagai penghematan.
 *
 * Variance = aktual - standar. Positif = unfavorable (biaya aktual melebihi standar), konsisten dengan
 * konvensi jurnal penyelesaian produksi (variance debit = tidak menguntungkan).
 */
class ComputeProductionCostVarianceAction
{
    /** Desimal DB (maks. decimal(15,4)); menolak notasi ilmiah dan overflow digit. */
    private const DECIMAL_PATTERN = '/\A-?\d{1,15}(\.\d{1,4})?\z/';

    /**
     * @return array{
     *     period: array{start_date: string, end_date: string, days: int},
     *     summary: array<string, mixed>,
     *     assumptions: array<string, mixed>,
     *     production_orders: list<array<string, mixed>>
     * }
     */
    public function execute(?int $companyId, ?int $branchId, ?int $productionOrderId, string $startDate, string $endDate): array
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

        $orders = $this->orders($companyId, $branchId, $productionOrderId, $start, $end);

        if ($orders === []) {
            return $this->empty($period);
        }

        $routingCosts = $this->standardRoutingCosts($companyId, $orders);

        $rows = [];
        $totalStandard = '0';
        $totalActual = '0';
        $accumulatedVariance = '0';
        $unfavorableCount = 0;

        foreach ($orders as $order) {
            $plannedQty = $this->amount($order->quantity);
            $actualQty = $this->amount($order->quantity_completed);

            $standardMaterial = $this->standardMaterial($order);
            $standardLabor = $routingCosts[$order->id]['labor'] ?? '0';
            $standardOverhead = $routingCosts[$order->id]['overhead'] ?? '0';
            $standardTotal = bcadd(bcadd($standardMaterial, $standardLabor, 8), $standardOverhead, 8);

            $actualMaterial = $this->actualMaterial($order);
            $actualLabor = '0';
            $actualOverhead = $this->amount($order->overhead_cost);
            $actualTotal = bcadd(bcadd($actualMaterial, $actualLabor, 8), $actualOverhead, 8);

            $materialVariance = bcsub($actualMaterial, $standardMaterial, 8);
            $laborVariance = bcsub($actualLabor, $standardLabor, 8);
            $overheadVariance = bcsub($actualOverhead, $standardOverhead, 8);
            $totalVariance = bcsub($actualTotal, $standardTotal, 8);
            $isUnfavorable = bccomp($totalVariance, '0', 8) === 1;

            if ($isUnfavorable) {
                $unfavorableCount++;
            }

            $totalStandard = bcadd($totalStandard, $standardTotal, 8);
            $totalActual = bcadd($totalActual, $actualTotal, 8);
            $accumulatedVariance = bcadd($accumulatedVariance, $totalVariance, 8);

            $rows[] = [
                'order_ulid' => (string) $order->ulid,
                'order_number' => (string) $order->order_number,
                'product_code' => $order->product->code,
                'product_name' => $order->product->name,
                'status' => (string) $order->status,
                'branch_id' => $order->branch_id !== null ? (int) $order->branch_id : null,
                'planned_qty' => BcMath::round($plannedQty, 2),
                'actual_qty' => BcMath::round($actualQty, 2),
                'standard_material_cost' => BcMath::round($standardMaterial, 2),
                'standard_labor_cost' => BcMath::round($standardLabor, 2),
                'standard_overhead_cost' => BcMath::round($standardOverhead, 2),
                'standard_total_cost' => BcMath::round($standardTotal, 2),
                'actual_material_cost' => BcMath::round($actualMaterial, 2),
                'actual_labor_cost' => BcMath::round($actualLabor, 2),
                'actual_overhead_cost' => BcMath::round($actualOverhead, 2),
                'actual_total_cost' => BcMath::round($actualTotal, 2),
                'material_variance' => BcMath::round($materialVariance, 2),
                'labor_variance' => BcMath::round($laborVariance, 2),
                'overhead_variance' => BcMath::round($overheadVariance, 2),
                'total_variance' => BcMath::round($totalVariance, 2),
                'is_unfavorable' => $isUnfavorable,
            ];
        }

        $totalStandard = BcMath::round($totalStandard, 2);
        $totalActual = BcMath::round($totalActual, 2);
        $totalVariance = BcMath::round($accumulatedVariance, 2);
        $variancePct = bccomp($totalStandard, '0', 2) === 1
            ? BcMath::round(bcmul(bcdiv($totalVariance, $totalStandard, 8), '100', 8), 2)
            : '0.00';

        return [
            'period' => $period,
            'summary' => [
                'total_orders' => count($rows),
                'unfavorable_orders' => $unfavorableCount,
                'total_standard_cost' => $totalStandard,
                'total_actual_cost' => $totalActual,
                'total_variance' => $totalVariance,
                'variance_pct' => $variancePct,
                'labor_recorded' => false,
            ],
            'assumptions' => [
                'actual_labor' => 'Production orders do not record actual direct labor hours; actual labor is reported as 0.00 and all recorded conversion cost is reported as overhead.',
            ],
            'production_orders' => $rows,
        ];
    }

    /**
     * Perintah produksi yang sudah mengonsumsi/menyelesaikan produksi pada rentang tanggal rencana.
     * Draft, released (belum ada aktual), dan cancelled (tidak berproduksi) dikecualikan.
     *
     * @return list<ProductionOrder>
     */
    private function orders(int $companyId, ?int $branchId, ?int $productionOrderId, Carbon $start, Carbon $end): array
    {
        return ProductionOrder::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->when($productionOrderId !== null, fn ($query) => $query->whereKey($productionOrderId))
            ->whereIn('status', [ProductionOrder::STATUS_COMPLETED, ProductionOrder::STATUS_IN_PROGRESS])
            ->whereNotNull('bom_version_id')
            ->whereDate('planned_start_date', '>=', $start)
            ->whereDate('planned_start_date', '<=', $end)
            ->with([
                'product:id,code,name',
                'items.product:id,code,name,cost',
            ])
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Biaya material standar per order: kuantitas rencana baris BOM (snapshot, sudah diskalakan
     * kuantitas order termasuk waste) x biaya standar unit produk bahan (`products.cost`).
     */
    private function standardMaterial(ProductionOrder $order): string
    {
        $total = '0';

        foreach ($order->items as $item) {
            $quantity = $this->amount($item->quantity_planned);
            $unitCost = $this->amount($item->product->cost);
            $total = bcadd($total, bcmul($quantity, $unitCost, 8), 8);
        }

        return $total;
    }

    /**
     * Biaya material aktual dari movement konsumsi material per order (`production_order_items.cost`
     * yang tertaut `stock_movement_id`). Cadangan `order.material_cost` bila baris tidak tertaut.
     */
    private function actualMaterial(ProductionOrder $order): string
    {
        $total = '0';
        $hasMovement = false;

        foreach ($order->items as $item) {
            if ($item->stock_movement_id === null) {
                continue;
            }

            $hasMovement = true;
            $total = bcadd($total, $this->amount($item->cost), 8);
        }

        if (! $hasMovement) {
            return $this->amount($order->material_cost);
        }

        return $total;
    }

    /**
     * Biaya labor + overhead standar per order dari operasi routing default tiap baris BOM versi order.
     *
     * `hours = (setup_minutes + run_minutes_per_unit x planned_qty) / 60`; setup dihitung sekali per
     * order. Bila satu baris punya beberapa routing aktif, hanya routing default (atau id terkecil)
     * dipakai agar biaya tidak terhitung ganda.
     *
     * @param  list<ProductionOrder>  $orders
     * @return array<int, array{labor: string, overhead: string}> order id => biaya
     */
    private function standardRoutingCosts(int $companyId, array $orders): array
    {
        $versionIds = array_values(array_unique(array_map(
            static fn (ProductionOrder $order): int => (int) $order->bom_version_id,
            $orders,
        )));

        $linesByVersion = $this->linesByVersion($companyId, $versionIds);

        if ($linesByVersion === []) {
            return [];
        }

        $lineIds = [];

        foreach ($linesByVersion as $lines) {
            foreach ($lines as $line) {
                $lineIds[] = (int) $line->id;
            }
        }

        $routingByLine = $this->defaultRoutingIds($companyId, $lineIds);

        if ($routingByLine === []) {
            return [];
        }

        $operationsByRouting = $this->operationsByRouting(array_values($routingByLine));
        $centerIds = [];

        foreach ($operationsByRouting as $operations) {
            foreach ($operations as $operation) {
                $centerIds[] = (int) $operation->work_center_id;
            }
        }

        $centers = WorkCenter::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->whereIn('id', array_values(array_unique($centerIds)))
            ->get()
            ->keyBy('id');

        $costs = [];

        foreach ($orders as $order) {
            $plannedQty = $this->amount($order->quantity);
            $labor = '0';
            $overhead = '0';

            foreach ($linesByVersion[(int) $order->bom_version_id] ?? [] as $line) {
                $routingId = $routingByLine[(int) $line->id] ?? null;

                if ($routingId === null) {
                    continue;
                }

                foreach ($operationsByRouting[$routingId] ?? [] as $operation) {
                    $center = $centers->get((int) $operation->work_center_id);

                    if ($center === null) {
                        continue;
                    }

                    $minutes = bcadd(
                        $this->amount($operation->setup_minutes),
                        bcmul($this->amount($operation->run_minutes_per_unit), $plannedQty, 8),
                        8,
                    );
                    $hours = bcdiv($minutes, '60', 8);

                    $labor = bcadd($labor, bcmul($hours, $this->amount($center->run_rate_per_hour), 8), 8);
                    $overhead = bcadd($overhead, bcmul($hours, $this->amount($center->overhead_rate_per_hour), 8), 8);
                }
            }

            $costs[$order->id] = ['labor' => $labor, 'overhead' => $overhead];
        }

        return $costs;
    }

    /**
     * @param  list<int>  $versionIds
     * @return array<int, list<BillOfMaterial>> version id => baris
     */
    private function linesByVersion(int $companyId, array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $grouped = [];

        $lines = BillOfMaterial::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->whereIn('bom_version_id', $versionIds)
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            $grouped[(int) $line->bom_version_id][] = $line;
        }

        return $grouped;
    }

    /**
     * Routing aktif default (fallback id terkecil) per baris BOM.
     *
     * @param  list<int>  $lineIds
     * @return array<int, int> bill_of_material_id => bom_routing_id
     */
    private function defaultRoutingIds(int $companyId, array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }

        $byLine = [];

        $routings = BomRouting::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->whereIn('bill_of_material_id', $lineIds)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get(['id', 'bill_of_material_id']);

        foreach ($routings as $routing) {
            $lineId = (int) $routing->bill_of_material_id;

            if (! array_key_exists($lineId, $byLine)) {
                $byLine[$lineId] = (int) $routing->id;
            }
        }

        return $byLine;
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

        $operations = BomRoutingOperation::query()
            ->whereIn('bom_routing_id', array_values(array_unique($routingIds)))
            ->orderBy('sequence')
            ->get();

        foreach ($operations as $operation) {
            $grouped[(int) $operation->bom_routing_id][] = $operation;
        }

        return $grouped;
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
                'total_orders' => 0,
                'unfavorable_orders' => 0,
                'total_standard_cost' => '0.00',
                'total_actual_cost' => '0.00',
                'total_variance' => '0.00',
                'variance_pct' => '0.00',
                'labor_recorded' => false,
            ],
            'assumptions' => [
                'actual_labor' => 'Production orders do not record actual direct labor hours; actual labor is reported as 0.00 and all recorded conversion cost is reported as overhead.',
            ],
            'production_orders' => [],
        ];
    }

    /**
     * Normalisasi nilai desimal nullable/kosong menjadi string numerik aman untuk BCMath.
     * Notasi ilmiah / overflow digit (bukan desimal kolom DB) ditolak menjadi '0' agar BCMath
     * tidak pernah menerima float/eksponensial.
     */
    private function amount(mixed $value): string
    {
        if ($value === null) {
            return '0';
        }

        $value = trim((string) $value);

        if ($value === '' || preg_match(self::DECIMAL_PATTERN, $value) !== 1) {
            return '0';
        }

        return $value;
    }
}

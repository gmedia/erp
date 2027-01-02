<?php

namespace App\Services\Inventory;

use App\Exceptions\ApiErrorException;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockReservation;
use App\Models\Warehouse;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Kalkulator peramalan permintaan deterministik (zero-LLM) per (produk, gudang).
 *
 * - Histori permintaan = pergerakan stok keluar `sales` (`stock_movements.quantity_out`) dalam
 *   jendela `lookback_days` (90/180/365 hari), terlingkup perusahaan aktif lewat
 *   {@see CompanyQueryScope} dan cabang dari filter yang sudah di-resolve controller.
 * - Rata-rata harian = total permintaan jendela / `lookback_days`.
 * - Indeks musiman sederhana diterapkan hanya bila tersedia >= 12 bulan histori penjualan;
 *   nilainya dibatasi 0.50-2.00 agar tidak melonjak ekstrem.
 * - `forecast_demand = rata-rata harian * horizon_days * indeks musiman`.
 * - `suggested_reorder_qty = max(0, forecast_demand + reorder_point - stok tersedia)`, di mana
 *   stok tersedia = saldo fisik terakhir - reservasi aktif dan `reorder_point` = `min_qty` titik
 *   pemesanan ulang aktif (0 bila belum dikonfigurasi).
 *
 * Seluruh aritmetika memakai BCMath; tidak ada cast float.
 */
class DemandForecastService
{
    public const SCALE = 4;

    public const OUTPUT_SCALE = 2;

    public const SEASONAL_SCALE = 4;

    public const HORIZONS = [30, 60, 90];

    public const LOOKBACKS = [90, 180, 365];

    public const DEFAULT_HORIZON_DAYS = 30;

    public const DEFAULT_LOOKBACK_DAYS = 90;

    public const SEASONAL_HISTORY_MONTHS = 12;

    public const SEASONAL_INDEX_MIN = '0.50';

    public const SEASONAL_INDEX_MAX = '2.00';

    /** Movement type aktual untuk pengiriman/penjualan di repo ini. */
    public const DEMAND_MOVEMENT_TYPES = ['sales'];

    public const CONFIDENCE_INSUFFICIENT = 'insufficient_history';

    public const CONFIDENCE_LOW = 'low';

    public const CONFIDENCE_MEDIUM = 'medium';

    public const CONFIDENCE_HIGH = 'high';

    private const ZERO = '0.0000';

    private const ZERO_OUTPUT = '0.00';

    private const ONE_SEASONAL = '1.0000';

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     as_of_date: string,
     *     horizon_days: int,
     *     lookback_days: int,
     *     rows: list<array<string, mixed>>,
     *     summary: array<string, mixed>
     * }
     */
    public function forecast(array $filters = []): array
    {
        $params = $this->normalizeParams($filters);
        $pairs = $this->collectPairs($params);
        $rows = $this->buildRows($pairs, $params);

        if ($params['only_reorder']) {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => bccomp((string) $row['suggested_reorder_qty'], '0', self::OUTPUT_SCALE) > 0,
            ));
        }

        return [
            'as_of_date' => $params['as_of_date'],
            'horizon_days' => $params['horizon_days'],
            'lookback_days' => $params['lookback_days'],
            'rows' => $rows,
            'summary' => $this->summarize($rows, $params),
        ];
    }

    /**
     * Tolak 403 bila filter produk/kategori menunjuk data perusahaan lain; baris global
     * (`company_id` null) tetap boleh dipakai.
     *
     * @param  array<string, mixed>  $filters
     */
    public function assertReferencesVisibleToCompany(array $filters, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        $productId = $this->nullableInt($filters['product_id'] ?? null);

        if (
            $productId !== null
            && Product::query()->whereKey($productId)->exists()
            && ! Product::query()->visibleToCompany($companyId)->whereKey($productId)->exists()
        ) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $categoryId = $this->nullableInt($filters['product_category_id'] ?? $filters['category_id'] ?? null);

        if ($categoryId === null) {
            return;
        }

        $category = ProductCategory::query()->whereKey($categoryId)->first(['id', 'company_id']);

        if ($category !== null && $category->company_id !== null && (int) $category->company_id !== $companyId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function rows(array $filters = []): array
    {
        return $this->forecast($filters)['rows'];
    }

    /**
     * Peramalan untuk satu pasangan produk-gudang, termasuk saat riwayat penjualan kosong.
     *
     * @return array<string, mixed>
     */
    public function forecastPair(
        int $productId,
        int $warehouseId,
        int $horizonDays = self::DEFAULT_HORIZON_DAYS,
        int $lookbackDays = self::DEFAULT_LOOKBACK_DAYS,
        ?int $companyId = null,
        ?Carbon $asOf = null,
    ): array {
        $product = Product::query()->with('category')->find($productId);
        $warehouse = Warehouse::query()->with('branch')->find($warehouseId);

        if ($product === null || $warehouse === null) {
            throw new InvalidArgumentException('Product or warehouse not found.');
        }

        $params = $this->normalizeParams([
            'company_id' => $companyId,
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'horizon_days' => $horizonDays,
            'lookback_days' => $lookbackDays,
            'as_of_date' => $asOf?->toDateString(),
        ]);

        $pair = [
            'product_id' => (int) $product->id,
            'warehouse_id' => (int) $warehouse->id,
            'product_code' => (string) $product->code,
            'product_name' => (string) $product->name,
            'category_id' => (int) $product->product_category_id,
            'category_name' => (string) $product->category->name,
            'warehouse_code' => $warehouse->code !== null ? (string) $warehouse->code : null,
            'warehouse_name' => (string) $warehouse->name,
            'branch_id' => $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null,
            'branch_name' => $warehouse->branch?->name !== null ? (string) $warehouse->branch->name : null,
        ];

        return $this->buildRows([$pair], $params)[0];
    }

    /**
     * Alias eksplisit untuk kalkulasi satu pasangan.
     *
     * @return array<string, mixed>
     */
    public function calculate(
        int $productId,
        int $warehouseId,
        int $horizonDays = self::DEFAULT_HORIZON_DAYS,
        int $lookbackDays = self::DEFAULT_LOOKBACK_DAYS,
        ?int $companyId = null,
        ?Carbon $asOf = null,
    ): array {
        return $this->forecastPair($productId, $warehouseId, $horizonDays, $lookbackDays, $companyId, $asOf);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     as_of: Carbon,
     *     as_of_date: string,
     *     horizon_days: int,
     *     lookback_days: int,
     *     company_id: int|null,
     *     branch_id: int|null,
     *     warehouse_id: int|null,
     *     product_category_id: int|null,
     *     product_id: int|null,
     *     search: string,
     *     only_reorder: bool
     * }
     */
    private function normalizeParams(array $filters): array
    {
        $horizon = (int) ($filters['horizon_days'] ?? self::DEFAULT_HORIZON_DAYS);

        if (! in_array($horizon, self::HORIZONS, true)) {
            throw new InvalidArgumentException('horizon_days must be one of 30, 60, 90.');
        }

        $lookback = (int) ($filters['lookback_days'] ?? self::DEFAULT_LOOKBACK_DAYS);

        if (! in_array($lookback, self::LOOKBACKS, true)) {
            throw new InvalidArgumentException('lookback_days must be one of 90, 180, 365.');
        }

        $asOfRaw = $filters['as_of_date'] ?? null;
        $asOf = is_string($asOfRaw) && trim($asOfRaw) !== ''
            ? Carbon::parse($asOfRaw)->startOfDay()
            : Carbon::today();

        $categoryId = $filters['product_category_id'] ?? $filters['category_id'] ?? null;

        return [
            'as_of' => $asOf,
            'as_of_date' => $asOf->toDateString(),
            'horizon_days' => $horizon,
            'lookback_days' => $lookback,
            'company_id' => $this->nullableInt($filters['company_id'] ?? null),
            'branch_id' => $this->nullableInt($filters['branch_id'] ?? null),
            'warehouse_id' => $this->nullableInt($filters['warehouse_id'] ?? null),
            'product_category_id' => $this->nullableInt($categoryId),
            'product_id' => $this->nullableInt($filters['product_id'] ?? null),
            'search' => is_string($filters['search'] ?? null) ? trim((string) $filters['search']) : '',
            'only_reorder' => filter_var($filters['only_reorder'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array{
     *     product_id: int,
     *     warehouse_id: int,
     *     product_code: string|null,
     *     product_name: string,
     *     category_id: int|null,
     *     category_name: string|null,
     *     warehouse_code: string|null,
     *     warehouse_name: string,
     *     branch_id: int|null,
     *     branch_name: string|null
     * }>
     */
    private function collectPairs(array $params): array
    {
        $pairs = [];

        foreach ([
            $this->stockMovementPairs($params),
            $this->reorderPointPairs($params),
        ] as $rows) {
            foreach ($rows as $row) {
                $key = $this->key((int) $row->warehouse_id, (int) $row->product_id);

                if (isset($pairs[$key])) {
                    continue;
                }

                $pairs[$key] = $this->pairFromRow($row);
            }
        }

        if ($params['product_id'] !== null && $params['warehouse_id'] !== null) {
            $key = $this->key($params['warehouse_id'], $params['product_id']);

            if (! isset($pairs[$key])) {
                $row = $this->explicitPair($params);

                if ($row !== null) {
                    $pairs[$key] = $this->pairFromRow($row);
                }
            }
        }

        return array_values($pairs);
    }

    /**
     * @return array{
     *     product_id: int,
     *     warehouse_id: int,
     *     product_code: string|null,
     *     product_name: string,
     *     category_id: int|null,
     *     category_name: string|null,
     *     warehouse_code: string|null,
     *     warehouse_name: string,
     *     branch_id: int|null,
     *     branch_name: string|null
     * }
     */
    private function pairFromRow(stdClass $row): array
    {
        return [
            'product_id' => (int) $row->product_id,
            'warehouse_id' => (int) $row->warehouse_id,
            'product_code' => $row->product_code !== null ? (string) $row->product_code : null,
            'product_name' => (string) $row->product_name,
            'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
            'category_name' => $row->category_name !== null ? (string) $row->category_name : null,
            'warehouse_code' => $row->warehouse_code !== null ? (string) $row->warehouse_code : null,
            'warehouse_name' => (string) $row->warehouse_name,
            'branch_id' => $row->branch_id !== null ? (int) $row->branch_id : null,
            'branch_name' => $row->branch_name !== null ? (string) $row->branch_name : null,
        ];
    }

    /**
     * Pasangan eksplisit dari filter produk + gudang, agar riwayat kosong tetap menghasilkan
     * baris bersih (`forecast_demand = 0.00`, `confidence = insufficient_history`).
     *
     * @param  array<string, mixed>  $params
     */
    private function explicitPair(array $params): ?stdClass
    {
        $query = DB::table('warehouses as w')
            ->join('products as p', function ($join) use ($params): void {
                $join->where('p.id', '=', $params['product_id']);
            })
            ->leftJoin('product_categories as pc', function ($join) use ($params): void {
                $join->on('pc.id', '=', 'p.product_category_id');
                $this->applyVisibleCategoryJoinScope($join, 'pc', $params['company_id']);
            })
            ->leftJoin('branches as b', 'b.id', '=', 'w.branch_id')
            ->where('w.id', $params['warehouse_id'])
            ->select([
                'p.id as product_id',
                'w.id as warehouse_id',
                'p.code as product_code',
                'p.name as product_name',
                'p.product_category_id as category_id',
                'pc.name as category_name',
                'w.code as warehouse_code',
                'w.name as warehouse_name',
                'w.branch_id as branch_id',
                'b.name as branch_name',
            ]);

        $this->applyVisibleProductScope($query, 'p', $params['company_id']);
        CompanyQueryScope::applyColumn($query, 'w.company_id', $params['company_id']);
        $this->applyPairFilters($query, $params, 'w.id', 'p.id');

        $row = $query->first();

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Collection<int, stdClass>
     */
    private function stockMovementPairs(array $params): Collection
    {
        return $this->pairQuery('stock_movements', 'sm', $params)->get();
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Collection<int, stdClass>
     */
    private function reorderPointPairs(array $params): Collection
    {
        return $this->pairQuery('warehouse_reorder_points', 'wrp', $params)
            ->where('wrp.is_active', true)
            ->get();
    }

    /**
     * Query pasangan produk-gudang dengan kolom, pengelompokan, dan filter yang sama.
     *
     * @param  array<string, mixed>  $params
     */
    private function pairQuery(string $table, string $alias, array $params): Builder
    {
        $query = DB::table($table . ' as ' . $alias)
            ->join('products as p', 'p.id', '=', $alias . '.product_id')
            ->leftJoin('product_categories as pc', function ($join) use ($params): void {
                $join->on('pc.id', '=', 'p.product_category_id');
                $this->applyVisibleCategoryJoinScope($join, 'pc', $params['company_id']);
            })
            ->join('warehouses as w', 'w.id', '=', $alias . '.warehouse_id')
            ->leftJoin('branches as b', 'b.id', '=', 'w.branch_id')
            ->select([
                $alias . '.product_id',
                $alias . '.warehouse_id',
                'p.code as product_code',
                'p.name as product_name',
                'p.product_category_id as category_id',
                'pc.name as category_name',
                'w.code as warehouse_code',
                'w.name as warehouse_name',
                'w.branch_id as branch_id',
                'b.name as branch_name',
            ])
            ->groupBy([
                $alias . '.product_id',
                $alias . '.warehouse_id',
                'p.code',
                'p.name',
                'p.product_category_id',
                'pc.name',
                'w.code',
                'w.name',
                'w.branch_id',
                'b.name',
            ]);

        $this->applyVisibleProductScope($query, 'p', $params['company_id']);
        CompanyQueryScope::applyColumn($query, $alias . '.company_id', $params['company_id']);
        CompanyQueryScope::applyColumn($query, 'w.company_id', $params['company_id']);
        $this->applyPairFilters($query, $params, $alias . '.warehouse_id', $alias . '.product_id');

        return $query;
    }

    /**
     * Produk terlihat untuk perusahaan aktif: milik perusahaan itu, atau baris global
     * (`company_id` null) yang tidak terikat cabang perusahaan lain (selaras `Product::visibleToCompany`).
     */
    private function applyVisibleProductScope(Builder $query, string $alias, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        $query->where(function ($inner) use ($alias, $companyId): void {
            $inner->where($alias . '.company_id', $companyId)
                ->orWhere(function ($global) use ($alias, $companyId): void {
                    $global->whereNull($alias . '.company_id')
                        ->where(function ($branch) use ($alias, $companyId): void {
                            $branch->whereNull($alias . '.branch_id')
                                ->orWhereIn($alias . '.branch_id', function ($sub) use ($companyId): void {
                                    $sub->select('id')->from('branches')->where('company_id', $companyId);
                                });
                        });
                });
        });
    }

    /**
     * Kategori hanya di-join bila milik perusahaan aktif atau baris global (`company_id` null).
     */
    private function applyVisibleCategoryJoinScope(JoinClause $join, string $alias, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        $join->where(function ($inner) use ($alias, $companyId): void {
            $inner->whereNull($alias . '.company_id')->orWhere($alias . '.company_id', $companyId);
        });
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function applyPairFilters(Builder $query, array $params, string $warehouseColumn, string $productColumn): void
    {
        if ($params['branch_id'] !== null) {
            $query->where('w.branch_id', $params['branch_id']);
        }

        if ($params['warehouse_id'] !== null) {
            $query->where($warehouseColumn, $params['warehouse_id']);
        }

        if ($params['product_category_id'] !== null) {
            $query->where('p.product_category_id', $params['product_category_id']);
        }

        if ($params['product_id'] !== null) {
            $query->where($productColumn, $params['product_id']);
        }

        if ($params['search'] === '') {
            return;
        }

        $like = '%' . addcslashes($params['search'], '%_\\') . '%';

        $query->where(function ($inner) use ($like): void {
            $inner->where('p.name', 'like', $like)
                ->orWhere('p.code', 'like', $like)
                ->orWhere('w.name', 'like', $like)
                ->orWhere('w.code', 'like', $like)
                ->orWhere('b.name', 'like', $like)
                ->orWhere('pc.name', 'like', $like);
        });
    }

    /**
     * @param  list<array{
     *     product_id: int,
     *     warehouse_id: int,
     *     product_code: string|null,
     *     product_name: string,
     *     category_id: int|null,
     *     category_name: string|null,
     *     warehouse_code: string|null,
     *     warehouse_name: string,
     *     branch_id: int|null,
     *     branch_name: string|null
     * }>  $pairs
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     */
    private function buildRows(array $pairs, array $params): array
    {
        if ($pairs === []) {
            return [];
        }

        $productIds = array_values(array_unique(array_column($pairs, 'product_id')));
        $warehouseIds = array_values(array_unique(array_column($pairs, 'warehouse_id')));
        /** @var Carbon $asOf */
        $asOf = $params['as_of'];

        $lookbackTotals = $this->loadLookbackTotals($productIds, $warehouseIds, $params);
        $monthlyBuckets = $this->loadMonthlyBuckets($productIds, $warehouseIds, $params);
        $onHand = $this->loadOnHand($productIds, $warehouseIds, $params);
        $reserved = $this->loadReserved($productIds, $warehouseIds, $params);
        $reorderPoints = $this->loadReorderPoints($productIds, $warehouseIds, $params);

        $rows = [];

        foreach ($pairs as $pair) {
            $key = $this->key($pair['warehouse_id'], $pair['product_id']);
            $totalDemand = $lookbackTotals[$key]['total_demand'] ?? self::ZERO;
            $activeDays = (int) ($lookbackTotals[$key]['active_days'] ?? 0);
            $hasHistory = $activeDays > 0 && bccomp($totalDemand, '0', self::SCALE) > 0;

            $avgDaily = $hasHistory
                ? bcdiv($totalDemand, (string) $params['lookback_days'], self::SCALE)
                : self::ZERO;

            [$seasonalIndex, $seasonalApplied, $historyMonths] = $this->seasonalIndex(
                $monthlyBuckets[$key] ?? [],
                $asOf,
            );

            $forecastDemand = $hasHistory
                ? BcMath::round(
                    bcmul(
                        bcmul($avgDaily, (string) $params['horizon_days'], 8),
                        $seasonalIndex,
                        8,
                    ),
                    self::OUTPUT_SCALE,
                )
                : self::ZERO_OUTPUT;

            $onHandQty = $onHand[$key] ?? self::ZERO;
            $reservedQty = $reserved[$key] ?? self::ZERO;
            $availableStock = bcsub($onHandQty, $reservedQty, self::SCALE);
            $reorderPoint = $reorderPoints[$key] ?? self::ZERO;

            $rawSuggested = bcsub(
                bcadd($forecastDemand, $reorderPoint, self::SCALE),
                $availableStock,
                self::SCALE,
            );
            $suggested = bccomp($rawSuggested, '0', self::SCALE) > 0
                ? BcMath::round($rawSuggested, self::OUTPUT_SCALE)
                : self::ZERO_OUTPUT;

            $rows[] = [
                'product' => [
                    'id' => $pair['product_id'],
                    'code' => $pair['product_code'],
                    'name' => $pair['product_name'],
                    'category' => [
                        'id' => $pair['category_id'],
                        'name' => $pair['category_name'],
                    ],
                ],
                'warehouse' => [
                    'id' => $pair['warehouse_id'],
                    'code' => $pair['warehouse_code'],
                    'name' => $pair['warehouse_name'],
                    'branch' => [
                        'id' => $pair['branch_id'],
                        'name' => $pair['branch_name'],
                    ],
                ],
                'horizon_days' => $params['horizon_days'],
                'lookback_days' => $params['lookback_days'],
                'avg_daily_demand' => $this->output($avgDaily),
                'seasonal_index' => $seasonalIndex,
                'seasonal_applied' => $seasonalApplied,
                'history_months' => $historyMonths,
                'forecast_demand' => $forecastDemand,
                'on_hand_qty' => $this->output($onHandQty),
                'reserved_qty' => $this->output($reservedQty),
                'available_stock' => $this->output($availableStock),
                'current_stock' => $this->output($availableStock),
                'reorder_point' => $this->output($reorderPoint),
                'suggested_reorder_qty' => $suggested,
                'needs_reorder' => bccomp($suggested, '0', self::OUTPUT_SCALE) > 0,
                'confidence' => $this->confidence($hasHistory, $activeDays),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @param  array<string, mixed>  $params
     * @return array<string, array{total_demand: string, active_days: int}>
     */
    private function loadLookbackTotals(array $productIds, array $warehouseIds, array $params): array
    {
        /** @var Carbon $asOf */
        $asOf = $params['as_of'];
        $start = $asOf->copy()->subDays($params['lookback_days'] - 1)->startOfDay();
        $end = $asOf->copy()->endOfDay();

        $query = DB::table('stock_movements as sm')
            ->whereIn('sm.movement_type', self::DEMAND_MOVEMENT_TYPES)
            ->where('sm.quantity_out', '>', 0)
            ->whereIn('sm.product_id', $productIds)
            ->whereIn('sm.warehouse_id', $warehouseIds)
            ->whereBetween('sm.moved_at', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->groupBy('sm.warehouse_id', 'sm.product_id')
            ->selectRaw('sm.warehouse_id, sm.product_id, SUM(sm.quantity_out) as total_demand, COUNT(DISTINCT DATE(sm.moved_at)) as active_days');

        CompanyQueryScope::applyColumn($query, 'sm.company_id', $params['company_id']);

        $totals = [];

        foreach ($query->get() as $row) {
            $totals[$this->key((int) $row->warehouse_id, (int) $row->product_id)] = [
                'total_demand' => $this->normalize($row->total_demand),
                'active_days' => (int) $row->active_days,
            ];
        }

        return $totals;
    }

    /**
     * Total permintaan per bulan kalender (`YYYY-MM`) untuk jendela 12 bulan berjalan.
     *
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @param  array<string, mixed>  $params
     * @return array<string, array<string, string>>
     */
    private function loadMonthlyBuckets(array $productIds, array $warehouseIds, array $params): array
    {
        /** @var Carbon $asOf */
        $asOf = $params['as_of'];
        $start = $asOf->copy()->startOfMonth()->subMonthsNoOverflow(self::SEASONAL_HISTORY_MONTHS - 1)->startOfDay();
        $end = $asOf->copy()->endOfDay();

        $query = DB::table('stock_movements as sm')
            ->whereIn('sm.movement_type', self::DEMAND_MOVEMENT_TYPES)
            ->where('sm.quantity_out', '>', 0)
            ->whereIn('sm.product_id', $productIds)
            ->whereIn('sm.warehouse_id', $warehouseIds)
            ->whereBetween('sm.moved_at', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->groupByRaw("sm.warehouse_id, sm.product_id, DATE_FORMAT(sm.moved_at, '%Y-%m')")
            ->selectRaw("sm.warehouse_id, sm.product_id, DATE_FORMAT(sm.moved_at, '%Y-%m') as ym, SUM(sm.quantity_out) as total_demand");

        CompanyQueryScope::applyColumn($query, 'sm.company_id', $params['company_id']);

        $buckets = [];

        foreach ($query->get() as $row) {
            $key = $this->key((int) $row->warehouse_id, (int) $row->product_id);
            $ym = (string) $row->ym;
            $buckets[$key] ??= [];
            $buckets[$key][$ym] = $this->normalize($row->total_demand);
        }

        return $buckets;
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    private function loadOnHand(array $productIds, array $warehouseIds, array $params): array
    {
        $query = DB::table('stock_movements as sm_latest')
            ->whereIn('sm_latest.product_id', $productIds)
            ->whereIn('sm_latest.warehouse_id', $warehouseIds)
            ->whereNotExists(function ($inner): void {
                $inner->selectRaw('1')
                    ->from('stock_movements as sm_newer')
                    ->whereColumn('sm_newer.product_id', 'sm_latest.product_id')
                    ->whereColumn('sm_newer.warehouse_id', 'sm_latest.warehouse_id')
                    ->where(function ($newer): void {
                        $newer->whereColumn('sm_newer.moved_at', '>', 'sm_latest.moved_at')
                            ->orWhere(function ($tie): void {
                                $tie->whereColumn('sm_newer.moved_at', '=', 'sm_latest.moved_at')
                                    ->whereColumn('sm_newer.id', '>', 'sm_latest.id');
                            });
                    });
            })
            ->select(['sm_latest.warehouse_id', 'sm_latest.product_id', 'sm_latest.balance_after']);

        CompanyQueryScope::applyColumn($query, 'sm_latest.company_id', $params['company_id']);

        $balances = [];

        foreach ($query->get() as $row) {
            $balances[$this->key((int) $row->warehouse_id, (int) $row->product_id)] = $this->normalize($row->balance_after);
        }

        return $balances;
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    private function loadReserved(array $productIds, array $warehouseIds, array $params): array
    {
        $now = Carbon::now();

        $query = DB::table('stock_reservations')
            ->whereIn('status', StockReservation::HOLDING_STATUSES)
            ->where(function ($inner) use ($now): void {
                $inner->whereNull('expires_at')->orWhere('expires_at', '>', $now->toDateTimeString());
            })
            ->whereIn('product_id', $productIds)
            ->whereIn('warehouse_id', $warehouseIds)
            ->groupBy('warehouse_id', 'product_id')
            ->selectRaw('warehouse_id, product_id, SUM(GREATEST(reserved_qty - fulfilled_qty - released_qty, 0)) as held_qty');

        CompanyQueryScope::applyColumn($query, 'company_id', $params['company_id']);

        $reserved = [];

        foreach ($query->get() as $row) {
            $reserved[$this->key((int) $row->warehouse_id, (int) $row->product_id)] = $this->normalize($row->held_qty);
        }

        return $reserved;
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    private function loadReorderPoints(array $productIds, array $warehouseIds, array $params): array
    {
        $query = DB::table('warehouse_reorder_points')
            ->where('is_active', true)
            ->whereIn('product_id', $productIds)
            ->whereIn('warehouse_id', $warehouseIds)
            ->orderBy('id')
            ->select(['warehouse_id', 'product_id', 'min_qty']);

        CompanyQueryScope::applyColumn($query, 'company_id', $params['company_id']);

        $points = [];

        foreach ($query->get() as $row) {
            $key = $this->key((int) $row->warehouse_id, (int) $row->product_id);
            $minQty = $this->normalize($row->min_qty);

            if (! isset($points[$key]) || bccomp($minQty, $points[$key], self::SCALE) > 0) {
                $points[$key] = $minQty;
            }
        }

        return $points;
    }

    /**
     * @param  array<string, string>  $buckets  `YYYY-MM` => total permintaan
     * @return array{0: string, 1: bool, 2: int}
     */
    private function seasonalIndex(array $buckets, Carbon $asOf): array
    {
        $historyMonths = count($buckets);

        if ($historyMonths < self::SEASONAL_HISTORY_MONTHS) {
            return [self::ONE_SEASONAL, false, $historyMonths];
        }

        $totalAll = self::ZERO;
        $monthTotals = [];
        $monthCounts = [];

        foreach ($buckets as $ym => $total) {
            $totalAll = bcadd($totalAll, $total, self::SCALE);
            $month = (int) substr($ym, 5, 2);
            $monthTotals[$month] = bcadd($monthTotals[$month] ?? self::ZERO, $total, self::SCALE);
            $monthCounts[$month] = ($monthCounts[$month] ?? 0) + 1;
        }

        $overallAvg = bcdiv($totalAll, (string) $historyMonths, self::SCALE);

        if (bccomp($overallAvg, '0', self::SCALE) <= 0) {
            return [self::ONE_SEASONAL, false, $historyMonths];
        }

        $currentMonth = (int) $asOf->format('n');

        if (! isset($monthTotals[$currentMonth], $monthCounts[$currentMonth])) {
            return [self::ONE_SEASONAL, false, $historyMonths];
        }

        $currentAvg = bcdiv($monthTotals[$currentMonth], (string) $monthCounts[$currentMonth], self::SCALE);
        $index = bcdiv($currentAvg, $overallAvg, self::SEASONAL_SCALE);

        if (bccomp($index, self::SEASONAL_INDEX_MIN, self::SEASONAL_SCALE) < 0) {
            $index = self::SEASONAL_INDEX_MIN;
        }

        if (bccomp($index, self::SEASONAL_INDEX_MAX, self::SEASONAL_SCALE) > 0) {
            $index = self::SEASONAL_INDEX_MAX;
        }

        $index = BcMath::round($index, self::SEASONAL_SCALE);

        return [$index, bccomp($index, self::ONE_SEASONAL, self::SEASONAL_SCALE) !== 0, $historyMonths];
    }

    private function confidence(bool $hasHistory, int $activeDays): string
    {
        if (! $hasHistory) {
            return self::CONFIDENCE_INSUFFICIENT;
        }

        if ($activeDays >= 30) {
            return self::CONFIDENCE_HIGH;
        }

        if ($activeDays >= 14) {
            return self::CONFIDENCE_MEDIUM;
        }

        return self::CONFIDENCE_LOW;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function summarize(array $rows, array $params): array
    {
        $reorderItems = 0;
        $insufficientItems = 0;
        $seasonalItems = 0;
        $totalForecast = self::ZERO_OUTPUT;
        $totalSuggested = self::ZERO_OUTPUT;
        $totalAvailable = self::ZERO_OUTPUT;

        foreach ($rows as $row) {
            if ((bool) $row['needs_reorder']) {
                $reorderItems++;
            }

            if ($row['confidence'] === self::CONFIDENCE_INSUFFICIENT) {
                $insufficientItems++;
            }

            if ((bool) $row['seasonal_applied']) {
                $seasonalItems++;
            }

            $totalForecast = bcadd($totalForecast, (string) $row['forecast_demand'], self::OUTPUT_SCALE);
            $totalSuggested = bcadd($totalSuggested, (string) $row['suggested_reorder_qty'], self::OUTPUT_SCALE);
            $totalAvailable = bcadd($totalAvailable, (string) $row['available_stock'], self::OUTPUT_SCALE);
        }

        return [
            'as_of_date' => $params['as_of_date'],
            'horizon_days' => $params['horizon_days'],
            'lookback_days' => $params['lookback_days'],
            'total_items' => count($rows),
            'reorder_items' => $reorderItems,
            'insufficient_history_items' => $insufficientItems,
            'seasonal_items' => $seasonalItems,
            'total_forecast_demand' => $totalForecast,
            'total_suggested_reorder_qty' => $totalSuggested,
            'total_available_stock' => $totalAvailable,
        ];
    }

    private function key(int $warehouseId, int $productId): string
    {
        return $warehouseId . ':' . $productId;
    }

    private function normalize(mixed $value): string
    {
        $normalized = BcMath::normalizeDecimalString($value);

        return $normalized !== null ? bcadd($normalized, '0', self::SCALE) : self::ZERO;
    }

    private function output(string $value): string
    {
        return bcadd($value, '0', self::OUTPUT_SCALE);
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        $int = (int) $value;

        return $int > 0 ? $int : null;
    }
}

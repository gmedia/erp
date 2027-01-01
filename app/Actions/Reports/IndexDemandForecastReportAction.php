<?php

namespace App\Actions\Reports;

use App\Http\Requests\Reports\IndexDemandForecastReportRequest;
use App\Services\Inventory\DemandForecastService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;

class IndexDemandForecastReportAction
{
    private const NUMERIC_SORTS = [
        'available_stock',
        'reorder_point',
        'avg_daily_demand',
        'seasonal_index',
        'forecast_demand',
        'suggested_reorder_qty',
    ];

    public function __construct(
        private readonly DemandForecastService $service,
    ) {}

    /**
     * @return array{rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    public function report(IndexDemandForecastReportRequest $request, ?int $companyId = null): array
    {
        $report = $this->service->forecast($this->filters($request, $companyId));

        return [
            'rows' => $this->sortRows($report['rows'], $request),
            'summary' => $report['summary'],
        ];
    }

    /**
     * @return LengthAwarePaginator|Collection<int, array<string, mixed>>
     */
    public function execute(IndexDemandForecastReportRequest $request, ?int $companyId = null): LengthAwarePaginator|Collection
    {
        $report = $this->report($request, $companyId);

        if ($request->boolean('export')) {
            return collect($report['rows']);
        }

        return $this->paginate($request, $report['rows']);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function paginate(IndexDemandForecastReportRequest $request, array $rows): LengthAwarePaginator
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 15)));
        $page = max(1, (int) ($request->integer('page') ?: Paginator::resolveCurrentPage('page')));
        $total = count($rows);
        $items = array_slice($rows, ($page - 1) * $perPage, $perPage);

        return (new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]))->withQueryString();
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(IndexDemandForecastReportRequest $request, ?int $companyId): array
    {
        $categoryId = $request->filled('product_category_id')
            ? $request->integer('product_category_id')
            : ($request->filled('category_id') ? $request->integer('category_id') : null);

        return [
            'company_id' => $companyId,
            'branch_id' => $request->filled('branch_id') ? $request->integer('branch_id') : null,
            'warehouse_id' => $request->filled('warehouse_id') ? $request->integer('warehouse_id') : null,
            'product_id' => $request->filled('product_id') ? $request->integer('product_id') : null,
            'product_category_id' => $categoryId,
            'search' => $request->filled('search') ? $request->string('search')->toString() : '',
            'horizon_days' => $request->filled('horizon_days')
                ? $request->integer('horizon_days')
                : DemandForecastService::DEFAULT_HORIZON_DAYS,
            'lookback_days' => $request->filled('lookback_days')
                ? $request->integer('lookback_days')
                : DemandForecastService::DEFAULT_LOOKBACK_DAYS,
            'only_reorder' => $request->boolean('only_reorder'),
            'as_of_date' => $request->filled('as_of_date') ? $request->string('as_of_date')->toString() : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $rows, IndexDemandForecastReportRequest $request): array
    {
        $sortBy = $request->string('sort_by', 'suggested_reorder_qty')->toString();

        if ($sortBy === 'product_category_name') {
            $sortBy = 'category_name';
        }

        $allowed = [
            'product_name',
            'warehouse_name',
            'category_name',
            'branch_name',
            'available_stock',
            'reorder_point',
            'avg_daily_demand',
            'seasonal_index',
            'forecast_demand',
            'suggested_reorder_qty',
            'confidence',
        ];

        if (! in_array($sortBy, $allowed, true)) {
            $sortBy = 'suggested_reorder_qty';
        }

        $direction = strtolower($request->string('sort_direction', 'desc')->toString()) === 'asc' ? 'asc' : 'desc';

        usort($rows, function (array $a, array $b) use ($sortBy, $direction): int {
            $comparison = $this->compare($a, $b, $sortBy);

            if ($direction === 'desc') {
                $comparison = -$comparison;
            }

            if ($comparison !== 0) {
                return $comparison;
            }

            return $this->compareText($this->textValue($a, 'product_name'), $this->textValue($b, 'product_name'))
                ?: $this->compareText($this->textValue($a, 'warehouse_name'), $this->textValue($b, 'warehouse_name'))
                ?: ((int) data_get($a, 'product.id') <=> (int) data_get($b, 'product.id'))
                ?: ((int) data_get($a, 'warehouse.id') <=> (int) data_get($b, 'warehouse.id'));
        });

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function compare(array $a, array $b, string $sortBy): int
    {
        if (in_array($sortBy, self::NUMERIC_SORTS, true)) {
            return bccomp((string) ($a[$sortBy] ?? '0'), (string) ($b[$sortBy] ?? '0'), 4);
        }

        return $this->compareText($this->textValue($a, $sortBy), $this->textValue($b, $sortBy));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function textValue(array $row, string $key): string
    {
        return match ($key) {
            'product_name' => (string) data_get($row, 'product.name', ''),
            'warehouse_name' => (string) data_get($row, 'warehouse.name', ''),
            'category_name' => (string) data_get($row, 'product.category.name', ''),
            'branch_name' => (string) data_get($row, 'warehouse.branch.name', ''),
            'confidence' => (string) ($row['confidence'] ?? ''),
            default => (string) ($row[$key] ?? ''),
        };
    }

    private function compareText(string $a, string $b): int
    {
        $natural = strnatcasecmp($a, $b);

        return $natural !== 0 ? $natural : strcmp($a, $b);
    }
}

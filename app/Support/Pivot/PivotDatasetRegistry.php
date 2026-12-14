<?php

namespace App\Support\Pivot;

use App\Exceptions\ApiErrorException;
use App\Models\Warehouse;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Registri dataset whitelist untuk pivot BI ad-hoc (T6A-PR8, #1420).
 *
 * Satu-satunya sumber identifier SQL pivot. Tidak ada tabel, kolom, join, atau ekspresi yang berasal
 * dari input pengguna: request hanya boleh menyebut `key` dimensi/metrik yang terdaftar di sini.
 *
 * Setiap dataset menyatakan:
 *   - base:       tabel + alias sumber (satu baris per fakta; journal = per baris jurnal)
 *   - joins:      join tetap (alias => tabel + klausa ON). Hanya dipasang bila dimensi/metrik memakainya
 *   - dateColumn: kolom tanggal (qualified) untuk filter rentang
 *   - dimensions: key => label, type, expression, join alias (null = tanpa join)
 *   - metrics:    key => label, function (count|sum), expression (null untuk count baris dasar)
 *
 * @phpstan-type Dimension array{label: string, type: string, expression: string, join: string|null}
 * @phpstan-type Metric array{label: string, function: string, expression: string|null, join: string|null}
 * @phpstan-type Join array{table: string, on: string}
 * @phpstan-type Definition array{
 *     label: string,
 *     base: string,
 *     joins: array<string, Join>,
 *     dateColumn: string,
 *     companyColumn: string,
 *     branchColumn: string|null,
 *     warehouseColumn: string|null,
 *     scopeJoins: list<string>,
 *     dimensions: array<string, Dimension>,
 *     metrics: array<string, Metric>,
 * }
 */
final class PivotDatasetRegistry
{
    public const DATASET_SALES_ORDERS = 'sales_orders';

    public const DATASET_PURCHASE_ORDERS = 'purchase_orders';

    public const DATASET_STOCK_MOVEMENTS = 'stock_movements';

    public const DATASET_JOURNAL_ENTRIES = 'journal_entries';

    /** Dimensi baris maksimal per pivot. */
    public const MAX_ROW_DIMENSIONS = 3;

    /** Dimensi kolom maksimal per pivot. */
    public const MAX_COLUMN_DIMENSIONS = 2;

    /** Metrik maksimal per pivot. */
    public const MAX_METRICS = 5;

    /** Filter maksimal per pivot. */
    public const MAX_FILTERS = 5;

    /** Rentang tanggal maksimal (hari). */
    public const MAX_DATE_RANGE_DAYS = 366;

    /** Jumlah sel hasil maksimal (kombinasi baris x kolom yang muncul). */
    public const MAX_RESULT_CELLS = 5000;

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return [
            self::DATASET_SALES_ORDERS,
            self::DATASET_PURCHASE_ORDERS,
            self::DATASET_STOCK_MOVEMENTS,
            self::DATASET_JOURNAL_ENTRIES,
        ];
    }

    public static function has(string $key): bool
    {
        return in_array($key, self::keys(), true);
    }

    /**
     * @return Definition
     *
     * @throws ApiErrorException 422 bila dataset tidak ada di whitelist
     */
    public static function definition(string $key): array
    {
        return match ($key) {
            self::DATASET_SALES_ORDERS => self::salesOrders(),
            self::DATASET_PURCHASE_ORDERS => self::purchaseOrders(),
            self::DATASET_STOCK_MOVEMENTS => self::stockMovements(),
            self::DATASET_JOURNAL_ENTRIES => self::journalEntries(),
            default => throw self::invalid(),
        };
    }

    /**
     * Query dasar dengan batas perusahaan dan cabang. Join hanya dipasang untuk alias yang dipakai
     * (`$usedJoins`), sehingga join baris-jurnal tidak melipatgandakan dataset tanpa perlu.
     *
     * @param  list<string>  $usedJoins  alias join yang dibutuhkan dimensi/metrik
     * @param  int|null  $companyId  perusahaan aktif (null = tanpa batas; hanya untuk caller tepercaya)
     * @param  list<int>|null  $branchIds  cabang yang boleh diakses (null = tanpa batas; [] = tidak ada baris)
     *
     * @throws ApiErrorException 422 bila dataset tidak ada di whitelist
     */
    public static function baseQuery(string $key, array $usedJoins, ?int $companyId, ?array $branchIds): Builder
    {
        $definition = self::definition($key);

        $query = DB::table($definition['base']);

        // Join yang dibutuhkan batas perusahaan/cabang selalu dipasang (scope tidak boleh menunjuk alias yatim).
        $scopeJoins = $definition['scopeJoins'];

        foreach ($definition['joins'] as $alias => $join) {
            if (in_array($alias, $usedJoins, true) || in_array($alias, $scopeJoins, true)) {
                $query->leftJoin("{$join['table']} as {$alias}", static function ($on) use ($join): void {
                    $on->whereRaw($join['on']);
                });
            }
        }

        CompanyQueryScope::applyColumn($query, $definition['companyColumn'], $companyId);
        self::applyBranchScope($query, $definition, $branchIds);

        return $query;
    }

    public static function invalid(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'pivot_report.invalid_definition', 'pivot_bi.invalid_definition');
    }

    /**
     * @param  Definition  $definition
     * @param  list<int>|null  $branchIds
     */
    private static function applyBranchScope(Builder $query, array $definition, ?array $branchIds): void
    {
        if ($branchIds === null) {
            return;
        }

        // Fail-closed: daftar kosong = tidak ada baris yang lolos.
        $ids = $branchIds === [] ? [0] : $branchIds;

        if ($definition['branchColumn'] !== null) {
            $query->whereIn($definition['branchColumn'], $ids);

            return;
        }

        // Dokumen gudang tidak punya branch_id: cabang diturunkan dari gudang.
        $warehouseIds = Warehouse::query()
            ->whereIn('branch_id', $ids)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $query->whereIn((string) $definition['warehouseColumn'], $warehouseIds === [] ? [0] : $warehouseIds);
    }

    /**
     * @return Definition
     */
    private static function salesOrders(): array
    {
        return self::fact(
            label: 'Sales Orders',
            base: 'sales_orders as so',
            joins: [
                'cu' => self::join('customers', 'cu.id = so.customer_id'),
                'br' => self::join('branches', 'br.id = so.branch_id'),
            ],
            dateColumn: 'so.order_date',
            companyColumn: 'so.company_id',
            branchColumn: 'so.branch_id',
            dimensions: [
                'status' => self::dimension('Status', 'so.status'),
                'customer' => self::dimension('Customer', 'cu.name', 'cu'),
                'branch' => self::dimension('Branch', 'br.name', 'br'),
                'month' => self::monthDimension('so.order_date'),
            ],
            metrics: self::orderMetrics('so'),
        );
    }

    /**
     * @return Definition
     */
    private static function purchaseOrders(): array
    {
        return self::fact(
            label: 'Purchase Orders',
            base: 'purchase_orders as po',
            joins: [
                'su' => self::join('suppliers', 'su.id = po.supplier_id'),
                'wh' => self::join('warehouses', 'wh.id = po.warehouse_id'),
            ],
            dateColumn: 'po.order_date',
            companyColumn: 'po.company_id',
            warehouseColumn: 'po.warehouse_id',
            dimensions: [
                'status' => self::dimension('Status', 'po.status'),
                'supplier' => self::dimension('Supplier', 'su.name', 'su'),
                'warehouse' => self::dimension('Warehouse', 'wh.name', 'wh'),
                'month' => self::monthDimension('po.order_date'),
            ],
            metrics: self::orderMetrics('po'),
        );
    }

    /**
     * @return Definition
     */
    private static function stockMovements(): array
    {
        return self::fact(
            label: 'Stock Movements',
            base: 'stock_movements as sm',
            joins: [
                'wh' => self::join('warehouses', 'wh.id = sm.warehouse_id'),
                'pr' => self::join('products', 'pr.id = sm.product_id'),
            ],
            dateColumn: 'sm.moved_at',
            companyColumn: 'sm.company_id',
            warehouseColumn: 'sm.warehouse_id',
            dimensions: [
                'movement_type' => self::dimension('Movement Type', 'sm.movement_type'),
                'warehouse' => self::dimension('Warehouse', 'wh.name', 'wh'),
                'product' => self::dimension('Product', 'pr.name', 'pr'),
                'month' => self::monthDimension('sm.moved_at'),
            ],
            metrics: [
                'count' => self::countMetric(),
                'sum:quantity_in' => self::sumMetric('Quantity In', 'sm.quantity_in'),
                'sum:quantity_out' => self::sumMetric('Quantity Out', 'sm.quantity_out'),
            ],
        );
    }

    /**
     * Basis per baris jurnal (journal_entry_lines): debit/kredit dijumlah per baris, tanpa penggandaan.
     *
     * @return Definition
     */
    private static function journalEntries(): array
    {
        return self::fact(
            label: 'Journal Entry Lines',
            base: 'journal_entry_lines as jl',
            joins: [
                'je' => self::join('journal_entries', 'je.id = jl.journal_entry_id'),
                'ac' => self::join('accounts', 'ac.id = jl.account_id'),
                'br' => self::join('branches', 'br.id = je.branch_id'),
            ],
            dateColumn: 'je.entry_date',
            companyColumn: 'je.company_id',
            branchColumn: 'je.branch_id',
            scopeJoins: ['je'],
            dimensions: [
                'status' => self::dimension('Status', 'je.status', 'je'),
                'account' => self::dimension('Account', 'ac.name', 'ac'),
                'branch' => self::dimension('Branch', 'br.name', 'br'),
                'month' => self::monthDimension('je.entry_date', 'je'),
            ],
            metrics: [
                'count' => self::countMetric('jl.id'),
                'sum:debit' => self::sumMetric('Debit', 'jl.debit'),
                'sum:credit' => self::sumMetric('Credit', 'jl.credit'),
            ],
        );
    }

    /**
     * Membentuk definisi dataset. Default: tanpa kolom gudang (dokumen cabang), tanpa scope join.
     *
     * @param  array<string, Join>  $joins
     * @param  array<string, Dimension>  $dimensions
     * @param  array<string, Metric>  $metrics
     * @param  list<string>  $scopeJoins
     * @return Definition
     */
    private static function fact(
        string $label,
        string $base,
        array $joins,
        string $dateColumn,
        string $companyColumn,
        array $dimensions,
        array $metrics,
        ?string $branchColumn = null,
        ?string $warehouseColumn = null,
        array $scopeJoins = [],
    ): array {
        return [
            'label' => $label,
            'base' => $base,
            'joins' => $joins,
            'dateColumn' => $dateColumn,
            'companyColumn' => $companyColumn,
            'branchColumn' => $branchColumn,
            'warehouseColumn' => $warehouseColumn,
            'scopeJoins' => $scopeJoins,
            'dimensions' => $dimensions,
            'metrics' => $metrics,
        ];
    }

    /**
     * Metrik standar dokumen order (sales/purchase): jumlah dokumen, grand total, dan subtotal.
     *
     * @return array<string, Metric>
     */
    private static function orderMetrics(string $alias): array
    {
        return [
            'count' => self::countMetric(),
            'sum:grand_total' => self::sumMetric('Grand Total', "{$alias}.grand_total"),
            'sum:subtotal' => self::sumMetric('Subtotal', "{$alias}.subtotal"),
        ];
    }

    /**
     * @return Join
     */
    private static function join(string $table, string $on): array
    {
        return ['table' => $table, 'on' => $on];
    }

    /**
     * @return Dimension
     */
    private static function dimension(string $label, string $expression, ?string $join = null, string $type = 'string'): array
    {
        return ['label' => $label, 'type' => $type, 'expression' => $expression, 'join' => $join];
    }

    /**
     * @return Dimension
     */
    private static function monthDimension(string $column, ?string $join = null): array
    {
        return self::dimension('Month', "DATE_FORMAT({$column}, '%Y-%m')", $join, 'date');
    }

    /**
     * @return Metric
     */
    private static function countMetric(?string $expression = null): array
    {
        return ['label' => 'Count', 'function' => 'count', 'expression' => $expression, 'join' => null];
    }

    /**
     * @return Metric
     */
    private static function sumMetric(string $label, string $expression): array
    {
        return ['label' => $label, 'function' => 'sum', 'expression' => $expression, 'join' => null];
    }
}

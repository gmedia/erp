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
        return [
            'label' => 'Sales Orders',
            'base' => 'sales_orders as so',
            'joins' => [
                'cu' => ['table' => 'customers', 'on' => 'cu.id = so.customer_id'],
                'br' => ['table' => 'branches', 'on' => 'br.id = so.branch_id'],
            ],
            'dateColumn' => 'so.order_date',
            'companyColumn' => 'so.company_id',
            'branchColumn' => 'so.branch_id',
            'warehouseColumn' => null,
            'scopeJoins' => [],
            'dimensions' => [
                'status' => ['label' => 'Status', 'type' => 'string', 'expression' => 'so.status', 'join' => null],
                'customer' => ['label' => 'Customer', 'type' => 'string', 'expression' => 'cu.name', 'join' => 'cu'],
                'branch' => ['label' => 'Branch', 'type' => 'string', 'expression' => 'br.name', 'join' => 'br'],
                'month' => ['label' => 'Month', 'type' => 'date', 'expression' => "DATE_FORMAT(so.order_date, '%Y-%m')", 'join' => null],
            ],
            'metrics' => [
                'count' => ['label' => 'Count', 'function' => 'count', 'expression' => null, 'join' => null],
                'sum:grand_total' => ['label' => 'Grand Total', 'function' => 'sum', 'expression' => 'so.grand_total', 'join' => null],
                'sum:subtotal' => ['label' => 'Subtotal', 'function' => 'sum', 'expression' => 'so.subtotal', 'join' => null],
            ],
        ];
    }

    /**
     * @return Definition
     */
    private static function purchaseOrders(): array
    {
        return [
            'label' => 'Purchase Orders',
            'base' => 'purchase_orders as po',
            'joins' => [
                'su' => ['table' => 'suppliers', 'on' => 'su.id = po.supplier_id'],
                'wh' => ['table' => 'warehouses', 'on' => 'wh.id = po.warehouse_id'],
            ],
            'dateColumn' => 'po.order_date',
            'companyColumn' => 'po.company_id',
            'branchColumn' => null,
            'warehouseColumn' => 'po.warehouse_id',
            'scopeJoins' => [],
            'dimensions' => [
                'status' => ['label' => 'Status', 'type' => 'string', 'expression' => 'po.status', 'join' => null],
                'supplier' => ['label' => 'Supplier', 'type' => 'string', 'expression' => 'su.name', 'join' => 'su'],
                'warehouse' => ['label' => 'Warehouse', 'type' => 'string', 'expression' => 'wh.name', 'join' => 'wh'],
                'month' => ['label' => 'Month', 'type' => 'date', 'expression' => "DATE_FORMAT(po.order_date, '%Y-%m')", 'join' => null],
            ],
            'metrics' => [
                'count' => ['label' => 'Count', 'function' => 'count', 'expression' => null, 'join' => null],
                'sum:grand_total' => ['label' => 'Grand Total', 'function' => 'sum', 'expression' => 'po.grand_total', 'join' => null],
                'sum:subtotal' => ['label' => 'Subtotal', 'function' => 'sum', 'expression' => 'po.subtotal', 'join' => null],
            ],
        ];
    }

    /**
     * @return Definition
     */
    private static function stockMovements(): array
    {
        return [
            'label' => 'Stock Movements',
            'base' => 'stock_movements as sm',
            'joins' => [
                'wh' => ['table' => 'warehouses', 'on' => 'wh.id = sm.warehouse_id'],
                'pr' => ['table' => 'products', 'on' => 'pr.id = sm.product_id'],
            ],
            'dateColumn' => 'sm.moved_at',
            'companyColumn' => 'sm.company_id',
            'branchColumn' => null,
            'warehouseColumn' => 'sm.warehouse_id',
            'scopeJoins' => [],
            'dimensions' => [
                'movement_type' => ['label' => 'Movement Type', 'type' => 'string', 'expression' => 'sm.movement_type', 'join' => null],
                'warehouse' => ['label' => 'Warehouse', 'type' => 'string', 'expression' => 'wh.name', 'join' => 'wh'],
                'product' => ['label' => 'Product', 'type' => 'string', 'expression' => 'pr.name', 'join' => 'pr'],
                'month' => ['label' => 'Month', 'type' => 'date', 'expression' => "DATE_FORMAT(sm.moved_at, '%Y-%m')", 'join' => null],
            ],
            'metrics' => [
                'count' => ['label' => 'Count', 'function' => 'count', 'expression' => null, 'join' => null],
                'sum:quantity_in' => ['label' => 'Quantity In', 'function' => 'sum', 'expression' => 'sm.quantity_in', 'join' => null],
                'sum:quantity_out' => ['label' => 'Quantity Out', 'function' => 'sum', 'expression' => 'sm.quantity_out', 'join' => null],
            ],
        ];
    }

    /**
     * Basis per baris jurnal (journal_entry_lines): debit/kredit dijumlah per baris, tanpa penggandaan.
     *
     * @return Definition
     */
    private static function journalEntries(): array
    {
        return [
            'label' => 'Journal Entry Lines',
            'base' => 'journal_entry_lines as jl',
            'joins' => [
                'je' => ['table' => 'journal_entries', 'on' => 'je.id = jl.journal_entry_id'],
                'ac' => ['table' => 'accounts', 'on' => 'ac.id = jl.account_id'],
                'br' => ['table' => 'branches', 'on' => 'br.id = je.branch_id'],
            ],
            'dateColumn' => 'je.entry_date',
            'companyColumn' => 'je.company_id',
            'branchColumn' => 'je.branch_id',
            'warehouseColumn' => null,
            'scopeJoins' => ['je'],
            'dimensions' => [
                'status' => ['label' => 'Status', 'type' => 'string', 'expression' => 'je.status', 'join' => 'je'],
                'account' => ['label' => 'Account', 'type' => 'string', 'expression' => 'ac.name', 'join' => 'ac'],
                'branch' => ['label' => 'Branch', 'type' => 'string', 'expression' => 'br.name', 'join' => 'br'],
                'month' => ['label' => 'Month', 'type' => 'date', 'expression' => "DATE_FORMAT(je.entry_date, '%Y-%m')", 'join' => 'je'],
            ],
            'metrics' => [
                'count' => ['label' => 'Count', 'function' => 'count', 'expression' => 'jl.id', 'join' => null],
                'sum:debit' => ['label' => 'Debit', 'function' => 'sum', 'expression' => 'jl.debit', 'join' => null],
                'sum:credit' => ['label' => 'Credit', 'function' => 'sum', 'expression' => 'jl.credit', 'join' => null],
            ],
        ];
    }
}

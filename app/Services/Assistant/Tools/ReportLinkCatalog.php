<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Peta statis laporan -> izin, route SPA, dan query key yang diizinkan (B6).
 *
 * Izin dicocokkan persis dengan middleware `permission:` di routes/api/reports.php
 * dan routes/api/general-ledger-report.php / stock-monitor.php. Tautan hanya berupa
 * path relatif `/reports/...` (atau route SPA yang sudah ada) dengan query ter-encode.
 */
final class ReportLinkCatalog
{
    /**
     * `also_requires` (opsional): izin tambahan yang juga wajib dimiliki (AND) agar tautan tidak mengarah ke halaman 403.
     *
     * @var array<string, array{permission: string, route: string, allowed_query_keys: list<string>, also_requires?: list<string>}>
     */
    private const ENTRIES = [
        'trial-balance' => [
            'permission' => 'trial_balance_report',
            'route' => '/reports/trial-balance',
            'allowed_query_keys' => ['fiscal_year_id'],
        ],
        'balance-sheet' => [
            'permission' => 'balance_sheet_report',
            'route' => '/reports/balance-sheet',
            'allowed_query_keys' => ['fiscal_year_id', 'comparison_year_id'],
        ],
        'income-statement' => [
            'permission' => 'income_statement_report',
            'route' => '/reports/income-statement',
            'allowed_query_keys' => ['fiscal_year_id', 'department_id'],
        ],
        'cash-flow' => [
            'permission' => 'cash_flow_report',
            'route' => '/reports/cash-flow',
            'allowed_query_keys' => ['fiscal_year_id'],
        ],
        'cash-flow-forecast' => [
            'permission' => 'cash_flow_forecast_report',
            'route' => '/reports/cash-flow-forecast',
            'allowed_query_keys' => ['scenario', 'horizon_days', 'granularity'],
        ],
        'subscription-billing-runs' => [
            'permission' => 'subscription',
            'route' => '/subscriptions/billing-runs',
            'allowed_query_keys' => ['branch_id', 'status'],
        ],
        'subscriptions' => [
            'permission' => 'subscription',
            'route' => '/subscriptions',
            'allowed_query_keys' => ['branch_id', 'status'],
        ],
        'general-ledger' => [
            'permission' => 'general_ledger_report',
            'route' => '/reports/general-ledger',
            'allowed_query_keys' => ['account_id', 'branch_id', 'start_date', 'end_date', 'journal_type'],
        ],
        'ar-outstanding' => [
            'permission' => 'ar_outstanding_report',
            'route' => '/reports/ar-outstanding',
            'allowed_query_keys' => ['branch_id', 'customer_id', 'as_of_date'],
        ],
        'ar-aging' => [
            'permission' => 'ar_aging_report',
            'route' => '/reports/ar-aging',
            'allowed_query_keys' => ['branch_id', 'customer_id', 'as_of_date'],
        ],
        'ap-outstanding' => [
            'permission' => 'ap_outstanding_report',
            'route' => '/reports/ap-outstanding',
            'allowed_query_keys' => ['branch_id', 'supplier_id', 'as_of_date'],
        ],
        'ap-aging' => [
            'permission' => 'ap_aging_report',
            'route' => '/reports/ap-aging',
            'allowed_query_keys' => ['branch_id', 'supplier_id', 'as_of_date'],
        ],
        'purchase-order-status' => [
            'permission' => 'purchase_order_status_report',
            'route' => '/reports/purchase-order-status',
            'allowed_query_keys' => ['supplier_id', 'warehouse_id', 'product_id', 'status', 'status_category', 'start_date', 'end_date'],
        ],
        'inventory-valuation' => [
            'permission' => 'inventory_valuation_report',
            'route' => '/reports/inventory-valuation',
            'allowed_query_keys' => ['product_id', 'warehouse_id', 'branch_id', 'category_id'],
        ],
        'project-profitability' => [
            'permission' => 'project_profitability_report',
            'route' => '/reports/project-profitability',
            'allowed_query_keys' => ['branch_id', 'customer_id', 'status', 'date_from', 'date_to'],
        ],
        'projects' => [
            'permission' => 'project',
            'route' => '/projects',
            'allowed_query_keys' => ['search'],
        ],
        'project-timesheets' => [
            'permission' => 'project_timesheet',
            'route' => '/projects/timesheets',
            'allowed_query_keys' => ['search'],
        ],
        'stock-monitor' => [
            'permission' => 'stock_monitor',
            'route' => '/stock-monitor',
            'allowed_query_keys' => ['product_id', 'warehouse_id', 'branch_id', 'category_id', 'low_stock_threshold'],
        ],
        'manufacturing-boms' => [
            'permission' => 'bom',
            'route' => '/manufacturing/boms',
            'allowed_query_keys' => ['search'],
        ],
        'manufacturing-production-orders' => [
            'permission' => 'production_order',
            'route' => '/manufacturing/production-orders',
            'allowed_query_keys' => ['search', 'status'],
        ],
        'manufacturing-mrp' => [
            'permission' => 'mrp_run',
            'route' => '/manufacturing/mrp',
            'allowed_query_keys' => ['search'],
        ],
        'consolidation' => [
            'permission' => 'consolidation_report',
            'route' => '/reports/consolidation',
            'allowed_query_keys' => ['run'],
            'also_requires' => ['view_all_companies'],
        ],
        'intercompany' => [
            'permission' => 'intercompany_transaction',
            'route' => '/accounting/intercompany',
            'allowed_query_keys' => [],
        ],
    ];

    /**
     * @return array<string, array{permission: string, route: string, allowed_query_keys: list<string>, also_requires?: list<string>}>
     */
    public function entries(): array
    {
        return self::ENTRIES;
    }

    /** Daftar izin unik seluruh katalog (untuk ReportLinkTool::permissionsAny). */
    public function permissions(): array
    {
        return array_values(array_unique(array_column(self::ENTRIES, 'permission')));
    }

    /**
     * Bangun tautan relatif aman untuk laporan. Null bila slug tak dikenal atau
     * user tidak memiliki izin laporan tersebut.
     *
     * @param  array<string, scalar|null>  $filters
     */
    public function buildLink(User $user, string $slug, array $filters = []): ?string
    {
        $entry = self::ENTRIES[$slug] ?? null;

        if ($entry === null || ! $this->hasAllPermissions($user, [$entry['permission'], ...($entry['also_requires'] ?? [])])) {
            return null;
        }

        $query = array_intersect_key(
            array_filter($filters, static fn (mixed $value): bool => $value !== null && $value !== ''),
            array_flip($entry['allowed_query_keys']),
        );

        $url = $entry['route'];

        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return $url;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function hasAllPermissions(User $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (! $user->employee?->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }
}

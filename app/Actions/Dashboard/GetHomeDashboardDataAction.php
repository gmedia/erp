<?php

namespace App\Actions\Dashboard;

use App\Models\ApprovalRequestStep;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SupplierBill;
use App\Models\User;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class GetHomeDashboardDataAction
{
    /**
     * @var list<string>
     */
    private const AR_PERMISSIONS = ['customer_invoice', 'ar_outstanding_report', 'ar_aging_report'];

    /**
     * @var list<string>
     */
    private const AP_PERMISSIONS = ['supplier_bill', 'ap_outstanding_report'];

    /**
     * @var list<string>
     */
    private const FINANCE_PERMISSIONS = ['journal_entry', 'financial_dashboard', 'income_statement_report'];

    /**
     * @var list<string>
     */
    private const OPEN_AR_STATUSES = ['sent', 'partially_paid', 'overdue'];

    /**
     * @var list<string>
     */
    private const OPEN_AP_STATUSES = ['confirmed', 'partially_paid', 'overdue'];

    /**
     * @var list<string>
     */
    private const OPEN_PO_STATUSES = ['draft', 'pending_approval', 'confirmed', 'partially_received'];

    /**
     * Build permission-filtered home dashboard widgets and shortcuts.
     * Never reads the global Auth facade: caller passes the authenticated user and resolved scopes.
     *
     * @return array{widgets: array<string, array<string, mixed>>, shortcuts: list<array{key: string, label: string, href: string, icon: string}>}
     */
    public function execute(User $user, ?int $companyId, ?int $branchId): array
    {
        $employee = $user->employee;
        $permissions = [];

        if ($employee !== null) {
            foreach ($employee->permissions()->pluck('name') as $name) {
                $permissions[(string) $name] = true;
            }
        }

        $can = static fn (string $permission): bool => isset($permissions[$permission]);
        $canAny = static function (array $names) use ($permissions): bool {
            foreach ($names as $name) {
                if (isset($permissions[$name])) {
                    return true;
                }
            }

            return false;
        };

        $widgets = [
            'pending_approvals' => $this->pendingApprovals($user),
        ];

        if ($canAny(self::AR_PERMISSIONS)) {
            $widgets['ar_overview'] = $this->arOverview($can, $companyId, $branchId);
        }

        if ($canAny(self::AP_PERMISSIONS)) {
            $widgets['ap_overview'] = $this->apOverview($can, $companyId, $branchId);
        }

        if ($canAny(self::FINANCE_PERMISSIONS)) {
            $widgets['finance_overview'] = $this->financeOverview($can, $companyId, $branchId);
        }

        if ($can('sales_order')) {
            $widgets['sales_overview'] = $this->salesOverview($companyId, $branchId);
        }

        if ($can('purchase_order')) {
            $widgets['purchasing_overview'] = $this->purchasingOverview($companyId, $branchId);
        }

        if ($can('stock_monitor')) {
            $widgets['inventory_overview'] = $this->inventoryOverview($companyId, $branchId);
        }

        $shortcuts = [];
        foreach ($this->shortcutCatalog() as $definition) {
            $permission = $definition['permission'];
            if ($permission !== null && ! $can($permission)) {
                continue;
            }

            $shortcuts[] = [
                'key' => $definition['key'],
                'label' => $definition['label'],
                'href' => $definition['href'],
                'icon' => $definition['icon'],
            ];
        }

        return ['widgets' => $widgets, 'shortcuts' => $shortcuts];
    }

    /**
     * Same pending-inbox query scope as AuthController::resolvePendingApprovalsCount (/api/me).
     *
     * @return array{count: int, href: string}
     */
    private function pendingApprovals(User $user): array
    {
        $count = 0;

        try {
            $count = ApprovalRequestStep::pendingInboxForUser((int) $user->id)->count();
        } catch (Throwable $e) {
            report($e);
        }

        return ['count' => $count, 'href' => '/my-approvals'];
    }

    /**
     * @param  callable(string): bool  $can
     * @return array<string, mixed>
     */
    private function arOverview(callable $can, ?int $companyId, ?int $branchId): array
    {
        $query = CustomerInvoice::query()
            // Low-selectivity status index triggers random ICP row fetches at scale; sequential company scan is faster.
            ->ignoreIndex('customer_invoices_status_index')
            ->whereIn('customer_invoices.status', self::OPEN_AR_STATUSES);
        CompanyQueryScope::apply($query, $companyId);
        if ($branchId !== null) {
            $query->where('customer_invoices.branch_id', $branchId);
        }

        // Fetch via get() then first(): LIMIT 1 from first() makes MariaDB choose a non-covering
        // status index range for scalar aggregates instead of a sequential company scan.
        $rows = $query->selectRaw('COUNT(*) AS open_count, COALESCE(SUM(customer_invoices.amount_due), 0) AS total_due')->get();
        $row = $rows->first();

        $href = '/customer-invoices';
        if (! $can('customer_invoice')) {
            $href = $can('ar_outstanding_report') ? '/reports/ar-outstanding' : '/reports/ar-aging';
        }

        return [
            'open_invoices' => (int) ($row?->getAttribute('open_count') ?? 0),
            'amount_due' => (string) ($row?->getAttribute('total_due') ?? '0'),
            'href' => $href,
        ];
    }

    /**
     * @param  callable(string): bool  $can
     * @return array<string, mixed>
     */
    private function apOverview(callable $can, ?int $companyId, ?int $branchId): array
    {
        $query = SupplierBill::query()
            ->ignoreIndex('supplier_bills_status_index')
            ->whereIn('supplier_bills.status', self::OPEN_AP_STATUSES);
        CompanyQueryScope::apply($query, $companyId);
        if ($branchId !== null) {
            $query->where('supplier_bills.branch_id', $branchId);
        }

        $rows = $query->selectRaw('COUNT(*) AS open_count, COALESCE(SUM(supplier_bills.amount_due), 0) AS total_due')->get();
        $row = $rows->first();

        return [
            'open_bills' => (int) ($row?->getAttribute('open_count') ?? 0),
            'amount_due' => (string) ($row?->getAttribute('total_due') ?? '0'),
            'href' => $can('supplier_bill') ? '/supplier-bills' : '/reports/ap-outstanding',
        ];
    }

    /**
     * Lightweight current-month journal counts from journal_entries header index
     * (deliberately avoids heavy GL line SUMs on the home dashboard).
     *
     * @param  callable(string): bool  $can
     * @return array<string, mixed>
     */
    private function financeOverview(callable $can, ?int $companyId, ?int $branchId): array
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth()->toDateString();
        $monthEnd = $now->copy()->endOfMonth()->toDateString();

        $base = JournalEntry::query()
            ->ignoreIndex('je_company_book_status_date_idx')
            ->whereBetween('journal_entries.entry_date', [$monthStart, $monthEnd]);
        CompanyQueryScope::apply($base, $companyId);
        if ($branchId !== null) {
            $base->where('journal_entries.branch_id', $branchId);
        }

        $href = '/journal-entries';
        if ($can('financial_dashboard')) {
            $href = '/financial-dashboard';
        } elseif (! $can('journal_entry')) {
            $href = '/reports/income-statement';
        }

        return [
            'posted_count' => (clone $base)->where('journal_entries.status', 'posted')->count(),
            'draft_count' => (clone $base)->where('journal_entries.status', 'draft')->count(),
            'period' => $now->format('Y-m'),
            'href' => $href,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function salesOverview(?int $companyId, ?int $branchId): array
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth()->toDateString();
        $monthEnd = $now->copy()->endOfMonth()->toDateString();

        $query = SalesOrder::query()
            ->whereBetween('sales_orders.order_date', [$monthStart, $monthEnd]);
        CompanyQueryScope::apply($query, $companyId);
        if ($branchId !== null) {
            $query->where('sales_orders.branch_id', $branchId);
        }

        $rows = $query->selectRaw(
            "COUNT(*) AS month_count, SUM(CASE WHEN sales_orders.status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_count"
        )->get();
        $row = $rows->first();

        return [
            'month_orders' => (int) ($row?->getAttribute('month_count') ?? 0),
            'confirmed_orders' => (int) ($row?->getAttribute('confirmed_count') ?? 0),
            'href' => '/sales-orders',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function purchasingOverview(?int $companyId, ?int $branchId): array
    {
        $query = PurchaseOrder::query()
            ->whereIn('purchase_orders.status', self::OPEN_PO_STATUSES);
        CompanyQueryScope::apply($query, $companyId);
        if ($branchId !== null) {
            $query->whereHas('warehouse', fn (Builder $warehouse) => $warehouse->where('warehouses.branch_id', $branchId));
        }

        return [
            'open_orders' => $query->count(),
            'href' => '/purchase-orders',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function inventoryOverview(?int $companyId, ?int $branchId): array
    {
        $query = Product::query()->where('products.status', 'active');
        CompanyQueryScope::apply($query, $companyId);
        if ($branchId !== null) {
            $query->where('products.branch_id', $branchId);
        }

        return [
            'active_products' => $query->count(),
            'href' => '/stock-monitor',
        ];
    }

    /**
     * Shortcut catalog grouped by domain so labels/hrefs/permissions stay easy to audit.
     * Catalog order preserves the three original shortcuts near the top for admin.
     *
     * @return list<array{key: string, permission: string|null, label: string, href: string, icon: string}>
     */
    private function shortcutCatalog(): array
    {
        return [
            ...$this->approvalShortcutCatalog(),
            ...$this->salesAndPurchasingShortcutCatalog(),
            ...$this->financeShortcutCatalog(),
            ...$this->masterShortcutCatalog(),
        ];
    }

    /**
     * @return list<array{key: string, permission: string|null, label: string, href: string, icon: string}>
     */
    private function approvalShortcutCatalog(): array
    {
        return [
            $this->shortcut('my-approvals', null, 'dashboard.home.shortcut_my_approvals', '/my-approvals', 'clipboard-check'),
            $this->shortcut('approval-monitoring', 'approval_monitoring', 'dashboard.home.shortcut_approval_monitoring', '/approval-monitoring', 'shield-check'),
        ];
    }

    /**
     * @return list<array{key: string, permission: string|null, label: string, href: string, icon: string}>
     */
    private function salesAndPurchasingShortcutCatalog(): array
    {
        return [
            $this->shortcut('purchase-orders', 'purchase_order', 'dashboard.home.shortcut_purchase_orders', '/purchase-orders', 'shopping-cart'),
            $this->shortcut('stock-monitor', 'stock_monitor', 'dashboard.home.shortcut_stock_monitor', '/stock-monitor', 'package-search'),
            $this->shortcut('customer-invoices', 'customer_invoice', 'dashboard.home.shortcut_customer_invoices', '/customer-invoices', 'file-text'),
            $this->shortcut('supplier-bills', 'supplier_bill', 'dashboard.home.shortcut_supplier_bills', '/supplier-bills', 'receipt'),
            $this->shortcut('sales-orders', 'sales_order', 'dashboard.home.shortcut_sales_orders', '/sales-orders', 'trending-up'),
        ];
    }

    /**
     * @return list<array{key: string, permission: string|null, label: string, href: string, icon: string}>
     */
    private function financeShortcutCatalog(): array
    {
        return [
            $this->shortcut('journal-entries', 'journal_entry', 'dashboard.home.shortcut_journal_entries', '/journal-entries', 'book-open'),
            $this->shortcut('financial-dashboard', 'financial_dashboard', 'dashboard.home.shortcut_financial_dashboard', '/financial-dashboard', 'chart-no-axes-combined'),
            $this->shortcut('business-health-check', 'business_health_check.view', 'dashboard.home.shortcut_business_health_check', '/reports/business-health-check', 'activity'),
        ];
    }

    /**
     * @return list<array{key: string, permission: string|null, label: string, href: string, icon: string}>
     */
    private function masterShortcutCatalog(): array
    {
        return [
            $this->shortcut('products', 'product', 'dashboard.home.shortcut_products', '/products', 'package'),
            $this->shortcut('employees', 'employee', 'dashboard.home.shortcut_employees', '/employees', 'building-2'),
            $this->shortcut('customers', 'customer', 'dashboard.home.shortcut_customers', '/customers', 'users'),
            $this->shortcut('suppliers', 'supplier', 'dashboard.home.shortcut_suppliers', '/suppliers', 'warehouse'),
            $this->shortcut('assets', 'asset', 'dashboard.home.shortcut_assets', '/assets', 'boxes'),
        ];
    }

    /**
     * @return array{key: string, permission: string|null, label: string, href: string, icon: string}
     */
    private function shortcut(string $key, ?string $permission, string $labelKey, string $href, string $icon): array
    {
        return [
            'key' => $key,
            'permission' => $permission,
            'label' => __($labelKey),
            'href' => $href,
            'icon' => $icon,
        ];
    }
}

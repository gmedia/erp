/**
 * Peta rute → slug panduan pengguna untuk tombol bantuan halaman.
 *
 * Semua pemetaan rute ke panduan tinggal di berkas ini. Halaman yang tidak
 * dipetakan tetap menampilkan tombol bantuan dengan isi umum dan tautan ke
 * daftar Panduan Pengguna.
 */
const ROUTE_HELP_SLUGS: Record<string, string> = {
    '/dashboard': 'dashboard',
    '/employees': 'employee',
    '/customers': 'customer',
    '/suppliers': 'supplier',
    '/branches': 'master-data',
    '/departments': 'master-data',
    '/positions': 'master-data',
    '/customer-categories': 'master-data',
    '/supplier-categories': 'master-data',
    '/pipelines': 'pipeline',
    '/asset-depreciation-runs': 'depreciation-run',
    '/customer-invoices': 'accounts-receivable',
    '/ar-receipts': 'accounts-receivable',
    '/credit-notes': 'accounts-receivable',
    '/supplier-bills': 'accounts-payable',
    '/ap-payments': 'accounts-payable',
    '/approval-flows': 'approvals',
    '/approval-delegations': 'approvals',
    '/approval-monitoring': 'approvals',
    '/approval-audit-trail': 'approvals',
    '/mobile-app-releases': 'mobile-app',
    '/mobile-app': 'mobile-app',
    '/admin-settings': 'admin-settings',
    '/system-health': 'system-health',
    '/reports/balance-sheet': 'financial-reports',
    '/reports/cash-flow': 'financial-reports',
    '/reports/comparative': 'financial-reports',
    '/reports/income-statement': 'financial-reports',
    '/reports/trial-balance': 'financial-reports',
    '/reports/trial-balance-detailed': 'financial-reports',
    '/reports/general-ledger': 'financial-reports',
    '/reports/assets/register': 'inventory-purchase-asset-reports',
    '/reports/book-value-depreciation': 'inventory-purchase-asset-reports',
    '/reports/maintenance-cost': 'inventory-purchase-asset-reports',
    '/reports/asset-stocktake-variances': 'inventory-purchase-asset-reports',
    '/reports/inventory-valuation': 'inventory-purchase-asset-reports',
    '/reports/inventory-stocktake-variance': 'inventory-purchase-asset-reports',
    '/reports/purchase-history': 'inventory-purchase-asset-reports',
    '/reports/purchase-order-status': 'inventory-purchase-asset-reports',
    '/reports/stock-movement': 'inventory-purchase-asset-reports',
    '/reports/stock-adjustment': 'inventory-purchase-asset-reports',
    '/reports/goods-receipt': 'inventory-purchase-asset-reports',
    '/reports/ap-aging': 'ap-ar-reports',
    '/reports/ap-outstanding': 'ap-ar-reports',
    '/reports/ap-payment-history': 'ap-ar-reports',
    '/reports/ar-aging': 'ap-ar-reports',
    '/reports/ar-outstanding': 'ap-ar-reports',
    '/reports/customer-statement': 'ap-ar-reports',
    '/reports/budget-variance': 'budgets',
};

const PREFIX_HELP_SLUGS: Array<[string, string]> = [
    ['/vehicle-loans', 'vehicle-loans'],
    ['/reports', 'financial-reports'],
];

const EXCLUDED_FIRST_SEGMENTS = new Set(['settings', 'user-guide']);

/** Kunci localStorage untuk preferensi pengguna "Sembunyikan bantuan halaman". */
export const PAGE_HELP_HIDDEN_KEY = 'erp.page_help_hidden';

export function resolvePageHelpSlug(pathname: string): string | null {
    const normalized = pathname.replace(/\/+$/, '') || '/';

    const exact = ROUTE_HELP_SLUGS[normalized];
    if (exact) {
        return exact;
    }

    for (const [prefix, slug] of PREFIX_HELP_SLUGS) {
        if (normalized === prefix || normalized.startsWith(`${prefix}/`)) {
            return slug;
        }
    }

    const [first] = normalized.split('/').filter(Boolean);

    if (!first || EXCLUDED_FIRST_SEGMENTS.has(first)) {
        return null;
    }

    return first;
}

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
    '/ess': 'hrm-payroll#portal-ess',
    '/customers': 'customer',
    '/suppliers': 'supplier',
    '/branches': 'master-data',
    '/companies': 'master-data',
    '/departments': 'master-data',
    '/positions': 'master-data',
    '/customer-categories': 'master-data',
    '/supplier-categories': 'master-data',
    '/pipelines': 'pipeline',
    '/asset-depreciation-runs': 'depreciation-run',
    '/customer-invoices': 'accounts-receivable#faktur-pelanggan',
    '/ar-receipts': 'accounts-receivable#penerimaan-piutang',
    '/credit-notes': 'accounts-receivable#nota-kredit',
    '/supplier-bills': 'accounts-payable#tagihan-pemasok',
    '/ap-payments': 'accounts-payable#pembayaran-utang',
    '/approval-flows': 'approvals',
    '/approval-delegations': 'approvals',
    '/approval-monitoring': 'approvals',
    '/approval-audit-trail': 'approvals',
    '/mobile-app-releases': 'mobile-app',
    '/mobile-app': 'mobile-app',
    '/subscriptions': 'subscriptions#langganan-pelanggan',
    '/subscriptions/plans': 'subscriptions#paket-langganan',
    '/subscriptions/billing-runs':
        'subscriptions#penagihan-langganan-billing-runs',
    // Sementara memakai panduan Jurnal Umum; T4D-PR9 memindahkannya ke panduan konsolidasi multi-entitas.
    '/accounting/intercompany': 'journal-entries',
    '/admin-settings': 'admin-settings',
    '/system-health': 'system-health',
    '/admin/api-keys': 'webhooks-api-keys#kunci-api-terlingkup',
    '/admin/webhooks': 'webhooks-api-keys#webhook-keluar',
    '/reports/balance-sheet': 'financial-reports#laporan-neraca',
    '/reports/cash-flow': 'financial-reports#laporan-arus-kas',
    '/reports/cash-flow-forecast': 'treasury-expense#proyeksi-arus-kas',
    '/reports/comparative': 'financial-reports#laporan-perbandingan',
    '/reports/income-statement': 'financial-reports#laporan-laba-rugi',
    '/reports/trial-balance': 'financial-reports#laporan-neraca-saldo',
    '/reports/trial-balance-detailed':
        'financial-reports#laporan-neraca-saldo-rinci',
    // TODO(T4D-PR9 #1116): arahkan ke `multi-entity-consolidation` setelah panduannya ditambahkan.
    '/reports/consolidation': 'financial-reports',
    '/reports/general-ledger': 'financial-reports#laporan-buku-besar',
    '/reports/assets/register':
        'inventory-purchase-asset-reports#laporan-register-aset',
    '/reports/book-value-depreciation':
        'inventory-purchase-asset-reports#laporan-penyusutan-nilai-buku',
    '/reports/maintenance-cost':
        'inventory-purchase-asset-reports#laporan-biaya-pemeliharaan',
    '/reports/asset-stocktake-variances':
        'inventory-purchase-asset-reports#selisih-stok-opname-aset',
    '/reports/inventory-valuation':
        'inventory-purchase-asset-reports#laporan-nilai-persediaan',
    '/reports/inventory-stocktake-variance':
        'inventory-purchase-asset-reports#selisih-stok-opname-persediaan',
    '/reports/purchase-history':
        'inventory-purchase-asset-reports#laporan-riwayat-pembelian',
    '/reports/purchase-order-status':
        'inventory-purchase-asset-reports#laporan-status-pesanan-pembelian',
    '/reports/stock-movement':
        'inventory-purchase-asset-reports#laporan-mutasi-stok',
    '/reports/stock-adjustment': 'inventory-purchase-asset-reports',
    '/reports/goods-receipt': 'inventory-purchase-asset-reports',
    '/reports/ap-aging': 'ap-ar-reports#laporan-umur-utang',
    '/reports/ap-outstanding': 'ap-ar-reports#laporan-utang-belum-lunas',
    '/reports/ap-payment-history': 'ap-ar-reports#riwayat-pembayaran-utang',
    '/reports/ar-aging': 'ap-ar-reports#laporan-umur-piutang',
    '/reports/ar-outstanding': 'ap-ar-reports#laporan-piutang-belum-lunas',
    '/reports/customer-statement': 'ap-ar-reports#laporan-mutasi-pelanggan',
    '/reports/budget-variance': 'budgets',
    '/manufacturing/boms': 'manufacturing-mrp#bill-of-materials-bom-bertingkat',
    '/manufacturing/production-orders': 'manufacturing-mrp#perintah-produksi',
    '/manufacturing/mrp': 'manufacturing-mrp#perencana-mrp',
    '/reports/project-profitability':
        'projects-psa#laporan-profitabilitas-proyek',
    '/projects/timesheets': 'projects-psa#timesheet',
};

const PREFIX_HELP_SLUGS: Array<[string, string]> = [
    ['/vehicle-loans', 'vehicle-loans'],
    ['/cash-advances', 'treasury-expense#uang-muka-karyawan-klaim-beban'],
    ['/expense-claims', 'treasury-expense#uang-muka-karyawan-klaim-beban'],
    ['/projects', 'projects-psa#proyek-wbs'],
    ['/reports', 'financial-reports'],
];

const EXCLUDED_FIRST_SEGMENTS = new Set(['settings', 'user-guide']);

/** Kunci localStorage untuk preferensi pengguna "Sembunyikan bantuan halaman". */
export const PAGE_HELP_HIDDEN_KEY = 'erp.page_help_hidden';

export interface PageHelpTarget {
    slug: string | null;
    section: string | null;
}

function splitTarget(target: string): PageHelpTarget {
    const [slug, section] = target.split('#');

    return { slug: slug || null, section: section || null };
}

/**
 * Petakan rute ke slug panduan dan (opsional) anchor bagian panduan gabungan.
 */
export function resolvePageHelpTarget(pathname: string): PageHelpTarget {
    const normalized = pathname.replace(/\/+$/, '') || '/';

    const exact = ROUTE_HELP_SLUGS[normalized];
    if (exact) {
        return splitTarget(exact);
    }

    for (const [prefix, slug] of PREFIX_HELP_SLUGS) {
        if (normalized === prefix || normalized.startsWith(`${prefix}/`)) {
            return splitTarget(slug);
        }
    }

    const [first] = normalized.split('/').filter(Boolean);

    if (!first || EXCLUDED_FIRST_SEGMENTS.has(first)) {
        return { slug: null, section: null };
    }

    return { slug: first, section: null };
}

export function resolvePageHelpSlug(pathname: string): string | null {
    return resolvePageHelpTarget(pathname).slug;
}

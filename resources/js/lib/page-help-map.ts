/**
 * Peta rute → slug panduan pengguna untuk tombol bantuan halaman.
 *
 * Semua pemetaan rute ke panduan tinggal di berkas ini. Halaman yang tidak
 * dipetakan tetap menampilkan tombol bantuan dengan isi umum dan tautan ke
 * daftar Panduan Pengguna.
 */
const MARKETPLACE_CONNECTIONS_HELP = {
    path: '/marketplace/connections',
    target: 'marketplace#koneksi-marketplace',
} as const;

const ROUTE_HELP_SLUGS: Record<string, string> = {
    '/dashboard': 'dashboard',
    '/employees': 'employee',
    '/ess': 'hrm-payroll#portal-ess',
    '/portal/vendor': 'external-portals#portal-mandiri-vendor',
    '/customers': 'customer',
    '/suppliers': 'supplier',
    '/blanket-agreements': 'blanket-agreements',
    '/branches': 'master-data',
    '/companies':
        'multi-entity-consolidation#master-perusahaan-pemilih-entitas',
    '/departments': 'master-data',
    '/positions': 'master-data',
    '/customer-categories': 'master-data',
    '/supplier-categories': 'master-data',
    '/pipelines': 'pipeline',
    '/asset-depreciation-runs': 'depreciation-run',
    '/asset-maintenance-schedules': 'asset-maintenance-schedules',
    '/recurring-documents': 'recurring-documents',
    '/customer-invoices': 'accounts-receivable#faktur-pelanggan',
    '/ar-receipts': 'accounts-receivable#penerimaan-piutang',
    '/customer-down-payments': 'accounts-receivable#uang-muka-pelanggan',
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
    '/accounting/intercompany':
        'multi-entity-consolidation#transaksi-antar-perusahaan-jurnal-cermin',
    '/intercompany-auto-docs': 'intercompany-auto-docs',
    '/finance/kontrabon': 'kontrabon-giro#kontrabon-tukar-faktur',
    '/finance/post-dated-checks': 'kontrabon-giro#giro-mundur-post-dated-check',
    '/admin-settings': 'admin-settings',
    '/personal-data-requests': 'personal-data-requests',
    '/support-tickets': 'support-tickets',
    '/purchase-rfqs': 'purchase-rfqs',
    '/personal-data-incidents': 'personal-data-incidents',
    '/settings/custom-fields': 'custom-fields-pivot#definisi-field-kustom',
    '/settings/data-migration': 'data-migration',
    '/system-health': 'system-health',
    '/admin/api-keys': 'webhooks-api-keys#kunci-api-terlingkup',
    '/admin/webhooks': 'webhooks-api-keys#webhook-keluar',
    '/admin/payment-gateways': 'payment-gateways',
    '/portal-accounts': 'external-portals#akun-portal-back-office',
    '/bank-reconciliations': 'external-portals#rekonsiliasi-bank-otomatis',
    '/portal/login': 'external-portals#login-portal',
    '/portal/customer': 'external-portals#dasbor-pelanggan',
    '/pos/terminals': 'pos-retail#mengelola-terminal-pos',
    '/wms/locations': 'wms-locations-waves#lokasi-gudang-zona-rak-bin',
    '/wms/pick-waves': 'wms-locations-waves#wave-picking-dan-batch-picking',
    '/wms/rf-scanner': 'wms-rf-offline',
    '/reports/wms-bin-occupancy': 'wms-locations-waves#laporan-okupansi-bin',
    '/pos/shifts': 'pos-retail#audit-shift-dan-z-report',
    '/pos/variances': 'pos-retail#rekonsiliasi-selisih-stok-offline',
    '/reports/balance-sheet': 'financial-reports#laporan-neraca',
    '/reports/business-health-check': 'business-health-check',
    '/reports/cash-flow': 'financial-reports#laporan-arus-kas',
    '/reports/cash-flow-forecast': 'treasury-expense#proyeksi-arus-kas',
    '/reports/demand-forecast': 'demand-forecast',
    '/reports/comparative': 'financial-reports#laporan-perbandingan',
    '/reports/income-statement': 'financial-reports#laporan-laba-rugi',
    '/reports/trial-balance': 'financial-reports#laporan-neraca-saldo',
    '/reports/trial-balance-detailed':
        'financial-reports#laporan-neraca-saldo-rinci',
    '/reports/consolidation':
        'multi-entity-consolidation#konsolidasi-multi-entitas-psak-221',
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
    '/reports/pivot-builder': 'custom-fields-pivot#pivot-builder',
    '/reports/pivot-analytics': 'pivot-analytics',
    '/manufacturing/boms': 'manufacturing-mrp#bill-of-materials-bom-bertingkat',
    '/manufacturing/production-orders': 'manufacturing-mrp#perintah-produksi',
    '/manufacturing/mrp': 'manufacturing-mrp#perencana-mrp',
    '/manufacturing/work-centers': 'advanced-manufacturing#work-centers',
    '/manufacturing/bom-routings': 'advanced-manufacturing#bom-routings',
    '/manufacturing/crp':
        'advanced-manufacturing#capacity-requirements-planning',
    '/manufacturing/qc-inspections': 'advanced-manufacturing#qc-inspections',
    '/manufacturing/subcontract-orders':
        'advanced-manufacturing#subcontract-orders',
    '/reports/production-cost-variance':
        'advanced-manufacturing#production-cost-variance',
    '/reports/project-profitability':
        'projects-psa#laporan-profitabilitas-proyek',
    '/projects/timesheets': 'projects-psa#timesheet',
    '/assistant': 'ai-assistant',
    '/coretax-exports': 'tax-coretax#ekspor-coretax-dan-gerbang-u6',
    '/tax-invoices': 'tax-coretax#faktur-pajak',
    '/tax-rules': 'tax-coretax#master-pajak-taxgroup-dan-taxrule',
    '/withholding-tax-slips': 'tax-coretax#bukti-potong-pph',
    '/reports/tax-reconciliation': 'tax-coretax#laporan-rekonsiliasi-spt',
    '/sales-orders':
        'sales-o2c#pesanan-penjualan-dan-milestone-billing-sales-order',
    '/sales-quotations': 'sales-o2c#penawaran-penjualan-sales-quotation',
    '/sales-returns':
        'sales-o2c#retur-penjualan-nota-kredit-dan-nota-retur-sales-return',
    '/sales-promotions': 'sales-promotions',
    '/delivery-orders': 'sales-o2c#surat-jalan-delivery-order',
    '/product-prices': 'sales-o2c#harga-produk-product-price',
    '/document-sequences': 'sales-o2c#nomor-dokumen-document-sequence',
    '/crm-leads': 'crm#mengelola-prospek',
    '/crm-opportunities': 'crm#mengelola-peluang',
    '/field-sales/visits': 'field-sales#check-in-dan-check-out',
    '/crm/inbox': 'crm#kotak-masuk-omnichannel',
    '/settings/omnichannel-channels': 'crm#kanal-omnichannel',
    [MARKETPLACE_CONNECTIONS_HELP.path]: MARKETPLACE_CONNECTIONS_HELP.target,
    '/hr/attendance': 'hrm-payroll#absensi-jadwal-shift-hari-libur',
    '/hr/leaves': 'hrm-payroll#pengajuan-cuti-lembur-pp-35-2021-approvalflow',
    '/hr/recruitment/vacancies': 'hrm-talent#recruitment',
    '/hr/recruitment/applicants': 'hrm-talent#recruitment',
    '/hr/recruitment/offers': 'hrm-talent#recruitment',
    '/hr/overtime': 'hrm-payroll#pengajuan-cuti-lembur-pp-35-2021-approvalflow',
    '/hr/payroll-runs': 'hrm-payroll#pengaturan-proses-penggajian',
    '/hr/payroll-settings': 'hrm-payroll#pengaturan-proses-penggajian',
    '/hrm/shift-patterns': 'hrm-talent#shift-scheduling',
    '/hrm/shift-rotations': 'hrm-talent#shift-scheduling',
    '/hrm/shift-swaps': 'hrm-talent#shift-scheduling',
    '/hrm/overtime-rules': 'hrm-talent#shift-scheduling',
    '/hrm/appraisal-cycles': 'hrm-talent#performance',
    '/hrm/kpi-indicators': 'hrm-talent#performance',
    '/hrm/employee-appraisals': 'hrm-talent#performance',
    '/exchange-rates':
        'multi-currency#kurs-komersial-psak-221-vs-kurs-pajak-kmk',
    '/fx-revaluations':
        'multi-currency#revaluasi-kurs-akhir-periode-jurnal-pembalik-otomatis',
    '/expense-categories': 'treasury-expense#kategori-beban',
    '/petty-cash': 'treasury-expense#kas-kecil-imprest',
    '/landed-costs': 'wms-advanced#biaya-tambahan-landed-cost',
    '/product-lots': 'wms-advanced#pelacakan-lot-kedaluwarsa-dan-nomor-seri',
    '/product-serials': 'wms-advanced#pelacakan-lot-kedaluwarsa-dan-nomor-seri',
    '/reorder-points':
        'wms-advanced#titik-pemesanan-ulang-stok-rendah-atp-draf-pr-1-klik',
    '/reports/profit-loss-by-department':
        'financial-reports#laporan-laba-rugi-per-departemen',
};

const PREFIX_HELP_SLUGS: Array<[string, string]> = [
    ['/blanket-agreements/', 'blanket-agreements'],
    [MARKETPLACE_CONNECTIONS_HELP.path, MARKETPLACE_CONNECTIONS_HELP.target],
    ['/reports/business-health-check', 'business-health-check'],
    ['/support-tickets', 'support-tickets'],
    ['/vehicle-loans', 'vehicle-loans'],
    ['/cash-advances', 'treasury-expense#uang-muka-karyawan-klaim-beban'],
    ['/expense-claims', 'treasury-expense#uang-muka-karyawan-klaim-beban'],
    ['/projects', 'projects-psa#proyek-wbs'],
    ['/reports', 'financial-reports'],
    ['/wms/pick-waves', 'wms-locations-waves#wave-picking-dan-batch-picking'],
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

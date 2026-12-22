<?php

namespace App\Services\Assistant\Tools;

/**
 * Memilih subset tool yang dikirim ke LLM per giliran (T2D-PR1, #996).
 *
 * Hanya menyeleksi dari `$authorizedTools` (hasil `ToolRegistry::toolsForUser()`
 * yang sudah lolos RBAC). Selector tidak pernah menambah tool baru, sehingga
 * tool di luar izin pengguna tidak dapat bocor lewat proses ini.
 */
final class ContextualToolSelector
{
    public const MAX_TOOLS_PER_TURN = 6;

    /** Tool yang selalu dipertahankan bila tersedia (panduan dan tautan laporan). */
    private const ALWAYS_KEEP = ['search_user_guide', 'report_link'];

    /** Kata kunci niat membuat/draft (ID/EN). Tool draft hanya aktif bila ada niat ini. */
    private const DRAFT_INTENT = [
        'buat', 'buatkan', 'ajukan', 'draft', 'draf', 'create', 'submit', 'siapkan',
        'formulir', 'form', 'prepare', 'order', 'pesan', 'pinjam',
    ];

    /**
     * Tool draft F2 -> kata kunci domain. Draft ikut hanya bila niat membuat DAN domain cocok,
     * atau niat membuat DAN rute halaman terkait (lihat DRAFT_PAGES).
     *
     * @var array<string, list<string>>
     */
    private const DRAFT_TOOLS = [
        'draft_vehicle_loan' => ['kendaraan', 'mobil', 'vehicle', 'vehicles', 'car', 'pinjaman', 'peminjaman', 'loan', 'loans'],
        'draft_purchase_request' => ['permintaan', 'pembelian', 'pr', 'purchase', 'request', 'requests'],
        'draft_sales_quotation' => ['penawaran', 'quotation', 'quotations', 'quote', 'quotes'],
        'draft_sales_order' => ['pesanan', 'penjualan', 'sales', 'orders'],
    ];

    /**
     * Segmen rute halaman -> tool draft terkait (dipakai bila pengguna sedang di halaman formulir terkait).
     *
     * @var array<string, list<string>>
     */
    private const DRAFT_PAGES = [
        'vehicle-loan' => ['draft_vehicle_loan'],
        'vehicle-loans' => ['draft_vehicle_loan'],
        'my-vehicle-loans' => ['draft_vehicle_loan'],
        'purchase-requests' => ['draft_purchase_request'],
        'sales-quotations' => ['draft_sales_quotation'],
        'sales-orders' => ['draft_sales_order'],
    ];

    /**
     * Kata kunci ID/EN -> tool domain. Dicocokkan sebagai kata utuh (case-insensitive).
     *
     * @var array<string, list<string>>
     */
    private const KEYWORD_TOOLS = [
        'stock_on_hand' => ['stok', 'stock', 'gudang', 'warehouse', 'inventory', 'inventori', 'barang', 'persediaan'],
        'ar_aging_summary' => ['piutang', 'receivable', 'receivables', 'ar', 'faktur', 'invoice', 'invoices', 'aging'],
        'customer_outstanding' => ['pelanggan', 'customer', 'customers', 'piutang', 'receivable', 'receivables', 'ar', 'faktur', 'invoice', 'invoices', 'outstanding', 'overdue'],
        'ap_aging_summary' => ['utang', 'hutang', 'payable', 'payables', 'ap', 'tagihan', 'bill', 'bills', 'aging'],
        'supplier_outstanding' => ['pemasok', 'supplier', 'suppliers', 'vendor', 'vendors', 'utang', 'hutang', 'payable', 'payables', 'ap', 'tagihan', 'bill', 'bills', 'outstanding', 'overdue'],
        'purchase_order_status' => ['po', 'pembelian', 'purchase', 'order', 'orders'],
        'asset_lookup' => ['aset', 'asset', 'assets', 'inventaris'],
        'my_pending_approvals' => ['persetujuan', 'approval', 'approvals', 'approve', 'menunggu', 'pending'],
        'my_vehicle_loans' => ['kendaraan', 'mobil', 'vehicle', 'vehicles', 'car', 'pinjam', 'pinjaman', 'peminjaman', 'loan', 'loans'],
        'sales_order_status' => ['so', 'sales', 'penjualan', 'pesanan', 'order', 'orders', 'pengiriman', 'delivery'],
        'tax_compliance_summary' => ['pajak', 'tax', 'ppn', 'pph', 'faktur', 'coretax', 'bupot', 'withholding', 'spt', 'masa'],
        'cash_flow_forecast' => ['kas', 'cash', 'cashflow', 'proyeksi', 'forecast', 'likuiditas', 'liquidity', 'shortfall', 'runway'],
        'payroll_summary' => ['payroll', 'penggajian', 'gaji', 'salary', 'salaries', 'slip', 'thr', 'bpjs', 'pph21', 'lembur'],
        'project_profitability' => ['proyek', 'project', 'projects', 'profitabilitas', 'profitability', 'margin', 'timesheet', 'wbs', 'psak'],
        'subscription_mrr_summary' => ['langganan', 'subscription', 'subscriptions', 'mrr', 'arr', 'churn', 'berlangganan', 'recurring', 'berulang', 'penagihan'],
        'manufacturing_summary' => ['produksi', 'manufaktur', 'manufacturing', 'production', 'bom', 'mrp', 'resep', 'kekurangan', 'shortage', 'material', 'bahan'],
        'consolidation_summary' => ['konsolidasi', 'konsolidasian', 'consolidation', 'consolidated', 'intercompany', 'eliminasi', 'elimination', 'eliminations', 'nci', 'cta', 'entitas', 'entity', 'entities', 'subsidiary', 'subsidiaries', 'induk', 'grup'],
        'business_health_summary' => ['kesehatan', 'health', 'skor', 'score', 'bhc', 'diagnostik', 'diagnostic', 'direksi'],
        'month_end_close_readiness' => ['tutup', 'ditutup', 'penutupan', 'kesiapan', 'readiness', 'closing', 'close', 'periode', 'period', 'fiskal', 'fiscal', 'buku', 'book', 'jurnal', 'journal', 'draft', 'posting'],
        'crm_pipeline_summary' => ['crm', 'pipeline', 'peluang', 'opportunity', 'opportunities', 'prospek', 'lead', 'leads', 'funnel', 'deal', 'deals'],
    ];

    /**
     * Konteks halaman (`page_context`) -> tool domain yang paling relevan.
     *
     * @var array<string, list<string>>
     */
    private const PAGE_TOOLS = [
        // Stok & gudang (rute SPA: resources/js/app-routes.tsx)
        'stock' => ['stock_on_hand'],
        'stock-monitor' => ['stock_on_hand'],
        'stock-transfers' => ['stock_on_hand'],
        'stock-adjustments' => ['stock_on_hand'],
        'stock-movements' => ['stock_on_hand'],
        'stock-movement' => ['stock_on_hand'],
        'stock-adjustment' => ['stock_on_hand'],
        'inventory' => ['stock_on_hand'],
        'inventory-stocktakes' => ['stock_on_hand'],
        'inventory-valuation' => ['stock_on_hand'],
        'warehouse' => ['stock_on_hand'],
        'warehouses' => ['stock_on_hand'],
        // Aset
        'asset' => ['asset_lookup'],
        'assets' => ['asset_lookup'],
        'asset-dashboard' => ['asset_lookup'],
        'asset-categories' => ['asset_lookup'],
        'asset-maintenances' => ['asset_lookup'],
        'asset-movements' => ['asset_lookup'],
        'asset-stocktakes' => ['asset_lookup'],
        'asset-stocktake-variances' => ['asset_lookup'],
        // Pembelian
        'purchase-order' => ['purchase_order_status'],
        'purchase-orders' => ['purchase_order_status'],
        'purchase-requests' => ['purchase_order_status'],
        'purchase-order-status' => ['purchase_order_status'],
        'purchase-history' => ['purchase_order_status'],
        'goods-receipts' => ['purchase_order_status'],
        'purchasing' => ['purchase_order_status'],
        // Piutang (AR)
        'ar' => ['ar_aging_summary', 'customer_outstanding'],
        'receivable' => ['ar_aging_summary', 'customer_outstanding'],
        'aging-dashboard' => ['ar_aging_summary', 'ap_aging_summary'],
        'ar-aging' => ['ar_aging_summary'],
        'ar-outstanding' => ['customer_outstanding'],
        'customer-invoices' => ['customer_outstanding'],
        'ar-receipts' => ['customer_outstanding'],
        'customers' => ['customer_outstanding'],
        'customer-statement' => ['customer_outstanding'],
        // Utang (AP)
        'ap' => ['ap_aging_summary', 'supplier_outstanding'],
        'payable' => ['ap_aging_summary', 'supplier_outstanding'],
        'ap-aging' => ['ap_aging_summary'],
        'ap-outstanding' => ['supplier_outstanding'],
        'supplier-bills' => ['supplier_outstanding'],
        'ap-payments' => ['supplier_outstanding'],
        'suppliers' => ['supplier_outstanding'],
        'ap-payment-history' => ['supplier_outstanding'],
        // Persetujuan
        'approval' => ['my_pending_approvals'],
        'my-approvals' => ['my_pending_approvals'],
        'approval-flows' => ['my_pending_approvals'],
        'approval-monitoring' => ['my_pending_approvals'],
        'approval-delegations' => ['my_pending_approvals'],
        'approval-audit-trail' => ['my_pending_approvals'],
        // Peminjaman kendaraan
        'vehicle-loan' => ['my_vehicle_loans'],
        'vehicle-loans' => ['my_vehicle_loans'],
        'my-vehicle-loans' => ['my_vehicle_loans'],
        // Penjualan (rute SPA: resources/js/app-routes.tsx)
        'sales-orders' => ['sales_order_status'],
        // Pajak (rute SPA: resources/js/app-routes.tsx)
        'tax-invoices' => ['tax_compliance_summary'],
        'withholding-tax-slips' => ['tax_compliance_summary'],
        // Langganan (rute SPA: resources/js/app-routes.tsx)
        'subscriptions' => ['subscription_mrr_summary'],
        'billing-runs' => ['subscription_mrr_summary'],
        // Proyeksi arus kas (rute SPA: resources/js/app-routes.tsx)
        'cash-flow-forecast' => ['cash_flow_forecast'],
        // Payroll (rute SPA /payroll-runs didaftarkan bersama UI payroll)
        'payroll-runs' => ['payroll_summary'],
        // Manufaktur (rute SPA: resources/js/app-routes.tsx)
        'manufacturing' => ['manufacturing_summary'],
        'boms' => ['manufacturing_summary'],
        'production-orders' => ['manufacturing_summary'],
        'mrp' => ['manufacturing_summary'],
        // Proyek & profitabilitas (rute SPA: resources/js/app-routes.tsx)
        'projects' => ['project_profitability'],
        'project-profitability' => ['project_profitability'],
        // Multi-entitas & konsolidasi (rute SPA: resources/js/app-routes.tsx)
        'consolidation' => ['consolidation_summary'],
        'intercompany' => ['consolidation_summary'],
        'companies' => ['consolidation_summary'],
        // Business Health Check (rute SPA didaftarkan bersama UI BHC-PR7)
        'business-health-check' => ['business_health_summary'],
        // Kesiapan tutup buku (rute SPA: resources/js/app-routes.tsx)
        'period-closings' => ['month_end_close_readiness'],
        'fiscal-years' => ['month_end_close_readiness'],
        'journal-entries' => ['month_end_close_readiness'],
    ];

    /**
     * @param  list<array<string, mixed>>  $authorizedTools  definisi tool OpenAI yang sudah lolos RBAC
     * @return list<array<string, mixed>>
     */
    public function select(array $authorizedTools, string $question, ?string $pageContext = null): array
    {
        $available = [];

        foreach ($authorizedTools as $definition) {
            $name = (string) ($definition['function']['name'] ?? '');

            if ($name !== '') {
                $available[$name] = $definition;
            }
        }

        $selected = [];

        // 1. Tool wajib: dipertahankan selama ada di daftar yang sudah diotorisasi.
        foreach (self::ALWAYS_KEEP as $name) {
            $this->take($name, $available, $selected);
        }

        // 2. Tool domain dari konteks halaman, lalu dari keyword pertanyaan.
        $pageKey = $this->normalizePageContext($pageContext);

        foreach (self::PAGE_TOOLS[$pageKey] ?? [] as $name) {
            $this->take($name, $available, $selected);
        }

        $tokens = $this->tokenize($question);

        // 2a. Tool draft F2 DIDAHULUKAN sebelum keyword read-only (anti-starvation): prompt campuran
        //     dengan banyak kata kunci stok/piutang tidak boleh menghabiskan kuota sebelum draft masuk.
        //     Hanya bila ada niat membuat/draft DAN (domain cocok ATAU halaman terkait).
        if ($tokens !== [] && array_intersect(self::DRAFT_INTENT, $tokens) !== []) {
            foreach (self::DRAFT_TOOLS as $name => $keywords) {
                if (array_intersect($keywords, $tokens) !== []) {
                    $this->take($name, $available, $selected);
                }
            }

            foreach (self::DRAFT_PAGES[$pageKey] ?? [] as $name) {
                $this->take($name, $available, $selected);
            }
        }

        foreach (self::KEYWORD_TOOLS as $name => $keywords) {
            if ($tokens !== [] && array_intersect($keywords, $tokens) !== []) {
                $this->take($name, $available, $selected);
            }
        }

        // 3. Isi deterministik hingga batas bila konteks belum cukup, agar pertanyaan umum tetap terlayani.
        //    Tool draft DILEWATI di sini: pertanyaan laporan/status biasa tidak boleh memunculkan draft.
        foreach ($available as $name => $definition) {
            if (count($selected) >= self::MAX_TOOLS_PER_TURN) {
                break;
            }

            if (isset(self::DRAFT_TOOLS[$name])) {
                continue;
            }

            $this->take($name, $available, $selected);
        }

        return array_values($selected);
    }

    /**
     * Pindahkan satu tool dari kandidat ke hasil bila belum ada dan masih ada kuota.
     *
     * @param  array<string, array<string, mixed>>  $available
     * @param  array<string, array<string, mixed>>  $selected
     */
    private function take(string $name, array $available, array &$selected): void
    {
        if (! isset($available[$name]) || isset($selected[$name])) {
            return;
        }

        if (count($selected) >= self::MAX_TOOLS_PER_TURN) {
            return;
        }

        $selected[$name] = $available[$name];
    }

    /**
     * Cocokkan segmen path (mis. "/vehicle-loans/request") secara utuh terhadap kunci
     * PAGE_TOOLS, bukan substring, agar "shop" tidak ikut memilih tool AP.
     */
    private function normalizePageContext(?string $pageContext): string
    {
        if ($pageContext === null) {
            return '';
        }

        // Query string dan fragment (mis. "/stock-monitor?branch=1#top") bukan bagian path.
        $path = preg_split('/[?#]/', trim($pageContext), 2)[0] ?? '';

        $segments = array_values(array_filter(
            explode('/', strtolower(trim($path))),
            fn (string $segment): bool => $segment !== '',
        ));

        foreach ($segments as $segment) {
            if (isset(self::PAGE_TOOLS[$segment]) || isset(self::DRAFT_PAGES[$segment])) {
                return $segment;
            }
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function tokenize(string $text): array
    {
        $normalized = mb_strtolower($text);
        $normalized = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalized);

        return array_values(array_filter(explode(' ', trim($normalized)), fn (string $t): bool => $t !== ''));
    }
}

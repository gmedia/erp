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

    /**
     * Kata kunci ID/EN -> tool domain. Dicocokkan sebagai kata utuh (case-insensitive).
     *
     * @var array<string, list<string>>
     */
    private const KEYWORD_TOOLS = [
        'stock_on_hand' => ['stok', 'stock', 'gudang', 'warehouse', 'inventory', 'inventori', 'barang', 'persediaan'],
        'ar_aging_summary' => ['piutang', 'receivable', 'receivables', 'ar', 'faktur', 'invoice', 'invoices', 'aging'],
        'customer_outstanding' => ['pelanggan', 'customer', 'customers', 'piutang', 'receivable', 'outstanding'],
        'ap_aging_summary' => ['utang', 'hutang', 'payable', 'payables', 'ap', 'tagihan', 'bill', 'bills', 'aging'],
        'supplier_outstanding' => ['pemasok', 'supplier', 'suppliers', 'vendor', 'utang', 'hutang', 'payable', 'outstanding'],
        'purchase_order_status' => ['po', 'pembelian', 'purchase', 'order', 'orders'],
        'asset_lookup' => ['aset', 'asset', 'assets', 'inventaris'],
        'my_pending_approvals' => ['persetujuan', 'approval', 'approvals', 'approve', 'menunggu', 'pending'],
        'my_vehicle_loans' => ['kendaraan', 'mobil', 'vehicle', 'vehicles', 'car', 'pinjam', 'peminjaman', 'loan', 'loans'],
    ];

    /**
     * Konteks halaman (`page_context`) -> tool domain yang paling relevan.
     *
     * @var array<string, list<string>>
     */
    private const PAGE_TOOLS = [
        'stock' => ['stock_on_hand'],
        'inventory' => ['stock_on_hand'],
        'warehouse' => ['stock_on_hand'],
        'ar' => ['ar_aging_summary', 'customer_outstanding'],
        'receivable' => ['ar_aging_summary', 'customer_outstanding'],
        'ap' => ['ap_aging_summary', 'supplier_outstanding'],
        'payable' => ['ap_aging_summary', 'supplier_outstanding'],
        'purchase-order' => ['purchase_order_status'],
        'purchasing' => ['purchase_order_status'],
        'asset' => ['asset_lookup'],
        'approval' => ['my_pending_approvals'],
        'my-approvals' => ['my_pending_approvals'],
        'vehicle-loan' => ['my_vehicle_loans'],
        'vehicle-loans' => ['my_vehicle_loans'],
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

        foreach (self::KEYWORD_TOOLS as $name => $keywords) {
            if ($tokens !== [] && array_intersect($keywords, $tokens) !== []) {
                $this->take($name, $available, $selected);
            }
        }

        // 3. Isi deterministik hingga batas bila konteks belum cukup, agar pertanyaan umum tetap terlayani.
        foreach ($available as $name => $definition) {
            if (count($selected) >= self::MAX_TOOLS_PER_TURN) {
                break;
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

        $segments = array_values(array_filter(
            explode('/', strtolower(trim($pageContext))),
            fn (string $segment): bool => $segment !== '',
        ));

        foreach ($segments as $segment) {
            if (isset(self::PAGE_TOOLS[$segment])) {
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

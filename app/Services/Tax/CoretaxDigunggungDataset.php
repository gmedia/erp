<?php

namespace App\Services\Tax;

use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\PosRefundItem;
use App\Models\Product;
use App\Models\TaxRule;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Agregasi Faktur Pajak Digunggung ritel POS (T6C-POS-PR10, #1262; blueprint §5.4 Masalah 3).
 *
 * Sumber data adalah `pos_orders`/`pos_order_items` bertreatment `digunggung` yang BELUM memiliki
 * Faktur Pajak B2B (`tax_invoice_id IS NULL`), sehingga PPN Keluaran tidak pernah dihitung ganda.
 * Baris keluaran adalah array agregat per `tax_rule_id` (bukan `Eloquent\Model`) agar gerbang U6
 * `CoretaxBatchDatasetResolver::hasUnapprovedRule()` wajib membaca `tax_rule_id` dari DTO ini.
 *
 * Retur digunggung dikurangkan pada masa pajak retur. Retur lintas masa pajak hanya mengurangi
 * kelompok sampai `DPP >= 0.00`; sisa pengurang dicatat `carry_to_amendment_amount` untuk
 * pembetulan SPT Masa asal sehingga XML CoreTax tidak pernah memuat DPP agregat negatif.
 *
 * `retail_lines` memecah setiap kelompok menjadi barang dan jasa untuk templat resmi DJP
 * ({@see CoretaxRetailInvoiceDataset}); rekap CSV dan laporan rekonsiliasi tetap per aturan pajak.
 *
 * @phpstan-type RetailLine array{selling_price: string, vat: string, first_order_id: int, last_order_id: int, last_sale_at: string}
 * @phpstan-type RetailAmounts array<string, array{selling_price: string, vat: string}>
 */
class CoretaxDigunggungDataset
{
    /**
     * Status pesanan yang omzetnya wajib masuk SPT Masa Digunggung.
     *
     * @var list<string>
     */
    private const ELIGIBLE_STATUSES = [
        PosOrder::STATUS_COMPLETED,
        PosOrder::STATUS_LATE_PERIOD_REVIEW,
        PosOrder::STATUS_REFUNDED,
    ];

    public static function isDigunggungType(string $exportType): bool
    {
        return in_array($exportType, CoretaxExportTemplate::DIGUNGGUNG_TYPES, true);
    }

    public function isDigunggung(CoretaxExportBatch $batch): bool
    {
        return self::isDigunggungType((string) $batch->export_type);
    }

    /**
     * Baris agregat siap ekspor untuk satu batch (tanpa klaim; simulasi ikut membaca yang terklaim).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(CoretaxExportBatch $batch): Collection
    {
        $result = $this->aggregate(
            $this->resolveCompanyId($batch),
            (int) $batch->branch_id,
            (int) $batch->tax_period_year,
            (int) $batch->tax_period_month,
            (bool) $batch->is_simulation,
        );

        return collect($this->exportableRows($result['rows']));
    }

    /**
     * Klaim pesanan/refund anggota batch secara atomik setelah gerbang U6 lolos (produksi).
     *
     * @param  callable(Collection<int, array<string, mixed>>): void  $gate
     * @return Collection<int, array<string, mixed>>
     */
    public function claim(CoretaxExportBatch $batch, callable $gate): Collection
    {
        return DB::transaction(function () use ($batch, $gate): Collection {
            $companyId = $this->resolveCompanyId($batch);
            $branchId = (int) $batch->branch_id;
            $year = (int) $batch->tax_period_year;
            $month = (int) $batch->tax_period_month;

            // Kunci kandidat SEBELUM membaca agregat (pola CoretaxBupot21Dataset::claim()) agar
            // dua worker paralel tidak pernah mengekspor pesanan/refund yang sama dua kali.
            if (! $batch->is_simulation) {
                $this->periodOrderQuery($companyId, $branchId, $year, $month, false)
                    ->select('pos_orders.id')
                    ->lockForUpdate()
                    ->pluck('pos_orders.id');

                $this->periodRefundQuery($companyId, $branchId, $year, $month, false)
                    ->select('pos_refunds.id')
                    ->lockForUpdate()
                    ->pluck('pos_refunds.id');
            }

            $result = $this->aggregate($companyId, $branchId, $year, $month, false);

            $rows = collect($this->exportableRows($result['rows']));
            $gate($rows);

            if ($result['order_ids'] !== []) {
                PosOrder::query()
                    ->whereIn('id', $result['order_ids'])
                    ->whereNull('coretax_export_batch_id')
                    ->update(['coretax_export_batch_id' => $batch->id]);
            }

            if ($result['refund_ids'] !== []) {
                PosRefund::query()
                    ->whereIn('id', $result['refund_ids'])
                    ->whereNull('coretax_export_batch_id')
                    ->update(['coretax_export_batch_id' => $batch->id]);
            }

            return $rows;
        });
    }

    /**
     * Lepas klaim batch yang gagal sebelum pesanan ditandai exported.
     */
    public function releaseClaims(CoretaxExportBatch $batch): void
    {
        PosOrder::query()
            ->where('coretax_export_batch_id', $batch->id)
            ->where('tax_status', '!=', PosOrder::TAX_STATUS_EXPORTED)
            ->update(['coretax_export_batch_id' => null]);

        PosRefund::query()
            ->where('coretax_export_batch_id', $batch->id)
            ->update(['coretax_export_batch_id' => null]);
    }

    /**
     * Tandai seluruh pesanan anggota batch final sebagai `exported` (idempoten).
     */
    public function markExported(CoretaxExportBatch $batch): void
    {
        PosOrder::query()
            ->where('coretax_export_batch_id', $batch->id)
            ->update(['tax_status' => PosOrder::TAX_STATUS_EXPORTED]);
    }

    /**
     * Total DPP/PPN batch dari baris agregat (netto setelah retur).
     *
     * @param  iterable<int, mixed>  $rows
     * @return array{dpp: string, tax: string}
     */
    public function totals(iterable $rows): array
    {
        $dpp = '0.00';
        $tax = '0.00';

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dpp = bcadd($dpp, $this->decimal($row['net_dpp'] ?? '0'), 2);
            $tax = bcadd($tax, $this->decimal($row['net_vat'] ?? '0'), 2);
        }

        return ['dpp' => $dpp, 'tax' => $tax];
    }

    /**
     * Selisih waktu PPN Digunggung: masa pajak SPT (`transacted_at`) vs periode GL
     * (`effective_posting_date`) ketika sync offline melewati `PeriodClosing`.
     *
     * `gl_vs_spt_timing_difference_vat` = PPN yang masa pajaknya periode ini tetapi GL-nya
     * bergeser ke periode lain, dikurangi PPN yang GL-nya periode ini tetapi masa pajaknya
     * periode lain. Nilai positif berarti GL periode ini lebih kecil dari SPT (bridge BHC PAT-01).
     *
     * @return array{spt_vat_posted_in_other_gl_period: string, gl_vat_from_other_spt_period: string, gl_vs_spt_timing_difference_vat: string}
     */
    public function timingDifference(?int $companyId, ?int $branchId, int $taxPeriodYear, int $taxPeriodMonth): array
    {
        $start = Carbon::create($taxPeriodYear, $taxPeriodMonth, 1)->startOfMonth()->toDateString();
        $end = Carbon::create($taxPeriodYear, $taxPeriodMonth, 1)->endOfMonth()->toDateString();

        $base = $this->baseOrderQuery($companyId, $branchId);
        $refunds = $this->baseRefundQuery($companyId, $branchId);

        $sptInPeriod = bcsub(
            $this->sumTaxAmount(
                (clone $base)
                    ->where('tax_period_year', $taxPeriodYear)
                    ->where('tax_period_month', $taxPeriodMonth)
                    ->where(fn (Builder $query): Builder => $query
                        ->whereDate('effective_posting_date', '<', $start)
                        ->orWhereDate('effective_posting_date', '>', $end)),
            ),
            $this->sumRefundTaxAmount(
                (clone $refunds)
                    ->where('tax_period_year', $taxPeriodYear)
                    ->where('tax_period_month', $taxPeriodMonth)
                    ->where(fn (Builder $query): Builder => $query
                        ->whereDate('effective_posting_date', '<', $start)
                        ->orWhereDate('effective_posting_date', '>', $end)),
            ),
            2,
        );

        $glInPeriod = bcsub(
            $this->sumTaxAmount(
                (clone $base)
                    ->whereDate('effective_posting_date', '>=', $start)
                    ->whereDate('effective_posting_date', '<=', $end)
                    ->where(fn (Builder $query): Builder => $query
                        ->where('tax_period_year', '!=', $taxPeriodYear)
                        ->orWhere('tax_period_month', '!=', $taxPeriodMonth)),
            ),
            $this->sumRefundTaxAmount(
                (clone $refunds)
                    ->whereDate('effective_posting_date', '>=', $start)
                    ->whereDate('effective_posting_date', '<=', $end)
                    ->where(fn (Builder $query): Builder => $query
                        ->where('tax_period_year', '!=', $taxPeriodYear)
                        ->orWhere('tax_period_month', '!=', $taxPeriodMonth)),
            ),
            2,
        );

        return [
            'spt_vat_posted_in_other_gl_period' => $sptInPeriod,
            'gl_vat_from_other_spt_period' => $glInPeriod,
            'gl_vs_spt_timing_difference_vat' => bcsub($sptInPeriod, $glInPeriod, 2),
        ];
    }

    /**
     * Agregasi lengkap untuk batch/laporan: baris per aturan pajak + id anggota batch.
     *
     * @return array{rows: list<array<string, mixed>>, order_ids: list<int>, refund_ids: list<int>}
     */
    public function aggregate(
        ?int $companyId,
        ?int $branchId,
        int $taxPeriodYear,
        int $taxPeriodMonth,
        bool $includeExported = true,
    ): array {
        $orderQuery = $this->periodOrderQuery($companyId, $branchId, $taxPeriodYear, $taxPeriodMonth, $includeExported);

        $orderIds = (clone $orderQuery)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $groups = $this->grossGroups($orderIds);

        /** @var Collection<int, PosRefund> $refunds */
        $refunds = $this->periodRefundQuery($companyId, $branchId, $taxPeriodYear, $taxPeriodMonth, $includeExported)->get();

        $refundIds = [];

        foreach ($refunds as $refund) {
            $applied = $this->applyRefund($groups, $refund);

            // Refund 100% carry-over tidak mengubah SPT masa ini: jangan diklaim agar bisa
            // dipakai ulang pada pembetulan masa asal, dan tidak memicu baris ekspor kosong.
            if (bccomp($applied['dpp'], '0.00', 2) > 0 || bccomp($applied['vat'], '0.00', 2) > 0) {
                $refundIds[] = (int) $refund->getKey();
            }
        }

        return [
            'rows' => array_values($groups),
            'order_ids' => $orderIds,
            'refund_ids' => $refundIds,
        ];
    }

    /**
     * @return Builder<PosOrder>
     */
    private function baseOrderQuery(?int $companyId, ?int $branchId): Builder
    {
        return PosOrder::query()
            ->when($branchId !== null, fn (Builder $query): Builder => $query->where('branch_id', $branchId))
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->where('tax_treatment', PosOrder::TAX_TREATMENT_DIGUNGGUNG)
            ->whereNull('tax_invoice_id')
            ->whereIn('status', self::ELIGIBLE_STATUSES);
    }

    /**
     * @return Builder<PosOrder>
     */
    private function periodOrderQuery(?int $companyId, ?int $branchId, int $taxPeriodYear, int $taxPeriodMonth, bool $includeExported): Builder
    {
        return $this->baseOrderQuery($companyId, $branchId)
            ->where('tax_period_year', $taxPeriodYear)
            ->where('tax_period_month', $taxPeriodMonth)
            ->when(! $includeExported, fn (Builder $query): Builder => $query->whereNull('coretax_export_batch_id'));
    }

    /**
     * Retur digunggung pada masa pajak retur (bukan masa pesanan asal).
     *
     * @return Builder<PosRefund>
     */
    private function baseRefundQuery(?int $companyId, ?int $branchId): Builder
    {
        return PosRefund::query()
            ->when($branchId !== null, fn (Builder $query): Builder => $query->where('branch_id', $branchId))
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->whereNull('nota_retur_tax_invoice_id')
            ->whereHas('order', fn (Builder $query): Builder => $query
                ->where('tax_treatment', PosOrder::TAX_TREATMENT_DIGUNGGUNG));
    }

    /**
     * @return Builder<PosRefund>
     */
    private function periodRefundQuery(?int $companyId, ?int $branchId, int $taxPeriodYear, int $taxPeriodMonth, bool $includeExported): Builder
    {
        return $this->baseRefundQuery($companyId, $branchId)
            ->with(['order.items.product', 'items.orderItem.product'])
            ->where('tax_period_year', $taxPeriodYear)
            ->where('tax_period_month', $taxPeriodMonth)
            ->when(! $includeExported, fn (Builder $query): Builder => $query->whereNull('coretax_export_batch_id'));
    }

    /**
     * Batch yang belum tersimpan (pre-validasi controller) tidak punya `company_id`; resolusi
     * lewat cabang agar agregasi tetap ter-scope ketat pada tenant pemilik cabang.
     */
    private function resolveCompanyId(CoretaxExportBatch $batch): ?int
    {
        if ($batch->company_id !== null) {
            return (int) $batch->company_id;
        }

        $companyId = Branch::query()->whereKey($batch->branch_id)->value('company_id');

        return $companyId !== null ? (int) $companyId : null;
    }

    /**
     * Baris yang benar-benar menghasilkan nilai ekspor. Grup yang hanya membawa carry-over
     * pembetulan (tanpa omzet/retur periode ini) tidak boleh muncul sebagai baris 0.00.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function exportableRows(array $rows): array
    {
        return array_values(array_filter(
            $rows,
            fn (array $row): bool => (int) $row['order_count'] > 0
                || bccomp((string) $row['refund_dpp'], '0.00', 2) !== 0
                || bccomp((string) $row['refund_vat'], '0.00', 2) !== 0,
        ));
    }

    /**
     * Kelompok bruto per `tax_rule_id` dari baris pesanan eligible.
     *
     * @param  list<int>  $orderIds
     * @return array<int, array<string, mixed>>
     */
    private function grossGroups(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = PosOrderItem::query()
            ->whereIn('pos_order_id', $orderIds)
            ->where(fn (Builder $query): Builder => $query
                ->where('dpp_amount', '>', 0)
                ->orWhere('tax_amount', '>', 0))
            ->groupByRaw('COALESCE(tax_rule_id, 0)')
            ->selectRaw('COALESCE(tax_rule_id, 0) AS tax_rule_id, COUNT(DISTINCT pos_order_id) AS order_count, COALESCE(SUM(dpp_amount), 0) AS total_dpp, COALESCE(SUM(tax_amount), 0) AS total_tax, MAX(dpp_multiplier_snapshot) AS multiplier_snapshot')
            ->get()
            ->map(fn (PosOrderItem $item): array => $item->toArray());

        $rules = TaxRule::query()
            ->whereIn('id', $rows->pluck('tax_rule_id')->map(fn ($id): int => (int) $id)->all())
            ->get()
            ->keyBy('id');

        $groups = [];
        $retailLines = $this->grossRetailLines($orderIds);

        foreach ($rows as $row) {
            $ruleId = (int) $row['tax_rule_id'];
            $rule = $rules->get($ruleId);
            $grossDpp = $this->decimal($row['total_dpp'] ?? '0');
            $grossVat = $this->decimal($row['total_tax'] ?? '0');
            $multiplier = $row['multiplier_snapshot'] ?? null;

            $groups[$ruleId] = [
                'tax_rule_id' => $ruleId,
                'tax_rule_approved' => $rule !== null && $rule->consultant_approved_at !== null,
                'tax_type' => $rule !== null ? (string) $rule->tax_type : 'ppn_output',
                'rate_percent_snapshot' => $rule !== null ? (string) $rule->rate_percent : '0.0000',
                'dpp_multiplier_snapshot' => $multiplier !== null
                    ? (string) $multiplier
                    : ($rule !== null ? (string) $rule->dpp_multiplier : '1.00000000'),
                'order_count' => (int) ($row['order_count'] ?? 0),
                'refund_count' => 0,
                'gross_dpp' => $grossDpp,
                'gross_vat' => $grossVat,
                'refund_dpp' => '0.00',
                'refund_vat' => '0.00',
                'net_dpp' => $grossDpp,
                'net_vat' => $grossVat,
                'carry_to_amendment_amount' => '0.00',
                'retail_lines' => $retailLines[$ruleId] ?? [],
            ];
        }

        return $groups;
    }

    /**
     * Harga jual sebelum PPN dan PPN per aturan pajak, dipisah antara barang (`A`) dan jasa (`B`).
     *
     * Harga jual diambil dari `line_total` dikurangi PPN, bukan dari `dpp_amount`: pada aturan eksklusif
     * kolom itu sudah dikalikan pengali DPP, sedangkan pada aturan inklusif belum. Pemisahan barang dan
     * jasa selaras dengan {@see Product::isStockable()}.
     *
     * @param  list<int>  $orderIds
     * @return array<int, array<string, RetailLine>>
     */
    private function grossRetailLines(array $orderIds): array
    {
        $rows = PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->whereIn('pos_order_items.pos_order_id', $orderIds)
            ->where(fn (Builder $query): Builder => $query
                ->where('pos_order_items.dpp_amount', '>', 0)
                ->orWhere('pos_order_items.tax_amount', '>', 0))
            ->groupBy('rule_id', 'good_service')
            ->selectRaw("COALESCE(pos_order_items.tax_rule_id, 0) AS rule_id, CASE WHEN products.type = 'service' THEN 'B' ELSE 'A' END AS good_service, SUM(pos_order_items.line_total - pos_order_items.tax_amount) AS selling_price, SUM(pos_order_items.tax_amount) AS vat, MIN(pos_orders.id) AS first_order_id, MAX(pos_orders.id) AS last_order_id, MAX(pos_orders.transacted_at) AS last_sale_at")
            ->toBase()
            ->get();

        $lines = [];

        foreach ($rows as $row) {
            $lines[(int) $row->rule_id][(string) $row->good_service] = [
                'selling_price' => $this->decimal($row->selling_price),
                'vat' => $this->decimal($row->vat),
                'first_order_id' => (int) $row->first_order_id,
                'last_order_id' => (int) $row->last_order_id,
                'last_sale_at' => (string) $row->last_sale_at,
            ];
        }

        return $lines;
    }

    /**
     * Kurangkan retur ke kelompok tarifnya; retur lintas masa hanya sampai DPP/PPN kelompok 0.
     *
     * @param  array<int, array<string, mixed>>  $groups
     * @return array{dpp: string, vat: string} total retur yang benar-benar mengurangi periode ini
     */
    private function applyRefund(array &$groups, PosRefund $refund): array
    {
        $allocations = $this->refundAllocations($refund);
        $appliedDppTotal = '0.00';
        $appliedVatTotal = '0.00';

        foreach ($allocations as $ruleId => $amounts) {
            if (! isset($groups[$ruleId])) {
                $groups[$ruleId] = $this->emptyGroup($ruleId);
            }

            $group = &$groups[$ruleId];
            $remainingDpp = bccomp($group['net_dpp'], '0.00', 2) > 0 ? $group['net_dpp'] : '0.00';
            $remainingVat = bccomp($group['net_vat'], '0.00', 2) > 0 ? $group['net_vat'] : '0.00';
            $refundDpp = $amounts['dpp'];
            $refundVat = $amounts['tax'];

            $appliedDpp = $refundDpp;
            $appliedVat = $refundVat;

            if (bccomp($appliedDpp, $remainingDpp, 2) > 0) {
                $appliedDpp = $remainingDpp;
                $appliedVat = bccomp($refundDpp, '0.00', 2) > 0
                    ? BcMath::round(bcdiv(bcmul($refundVat, $appliedDpp, 8), $refundDpp, 8), 2)
                    : '0.00';
                $group['carry_to_amendment_amount'] = bcadd(
                    $group['carry_to_amendment_amount'],
                    bcsub($refundDpp, $appliedDpp, 2),
                    2,
                );
            }

            // PPN tidak boleh negatif karena selisih pembulatan 1 rupiah antar item.
            if (bccomp($appliedVat, $remainingVat, 2) > 0) {
                $appliedVat = $remainingVat;
            }

            $group['refund_count'] = (int) $group['refund_count'] + 1;
            $group['refund_dpp'] = bcadd($group['refund_dpp'], $appliedDpp, 2);
            $group['refund_vat'] = bcadd($group['refund_vat'], $appliedVat, 2);
            $group['net_dpp'] = bcsub($group['gross_dpp'], $group['refund_dpp'], 2);
            $group['net_vat'] = bcsub($group['gross_vat'], $group['refund_vat'], 2);

            if (bccomp($group['net_dpp'], '0.00', 2) < 0) {
                $group['net_dpp'] = '0.00';
            }

            if (bccomp($group['net_vat'], '0.00', 2) < 0) {
                $group['net_vat'] = '0.00';
            }

            $group['retail_lines'] = $this->reduceRetailLines(
                $group['retail_lines'],
                $this->scaleRetailAmounts($amounts['retail'], $appliedDpp, $refundDpp),
            );

            $appliedDppTotal = bcadd($appliedDppTotal, $appliedDpp, 2);
            $appliedVatTotal = bcadd($appliedVatTotal, $appliedVat, 2);

            unset($group);
        }

        return ['dpp' => $appliedDppTotal, 'vat' => $appliedVatTotal];
    }

    /**
     * Retur barang mengurangi baris barang dan retur jasa mengurangi baris jasa. Sisanya mengurangi baris
     * lain pada aturan pajak yang sama, karena batas retur juga dihitung per aturan pajak.
     *
     * @param  array<string, RetailLine>  $lines
     * @param  RetailAmounts  $refund
     * @return array<string, RetailLine>
     */
    private function reduceRetailLines(array $lines, array $refund): array
    {
        foreach ($refund as $goodService => $amounts) {
            foreach (['selling_price', 'vat'] as $column) {
                $remaining = $amounts[$column];

                foreach ([$goodService, $goodService === 'A' ? 'B' : 'A'] as $target) {
                    if (! isset($lines[$target])) {
                        continue;
                    }

                    $available = $lines[$target][$column];
                    $reduction = bccomp($remaining, $available, 2) > 0 ? $available : $remaining;
                    $lines[$target][$column] = bcsub($available, $reduction, 2);
                    $remaining = bcsub($remaining, $reduction, 2);
                }
            }
        }

        return $lines;
    }

    /**
     * @param  RetailAmounts  $amounts
     * @return RetailAmounts
     */
    private function scaleRetailAmounts(array $amounts, string $part, string $whole): array
    {
        if (bccomp($part, $whole, 2) === 0) {
            return $amounts;
        }

        return array_map(fn (array $line): array => [
            'selling_price' => $this->proportion($line['selling_price'], $part, $whole),
            'vat' => $this->proportion($line['vat'], $part, $whole),
        ], $amounts);
    }

    /**
     * Alokasi DPP/PPN retur per `tax_rule_id`: rincian item bila ada, selain itu proporsional
     * terhadap DPP item pesanan asal (retur header-only / refund tunai).
     *
     * @return array<int, array{dpp: string, tax: string, retail: RetailAmounts}>
     */
    private function refundAllocations(PosRefund $refund): array
    {
        $allocations = [];

        /** @var PosRefundItem $item */
        foreach ($refund->items as $item) {
            // Aturan pajak null/0 tetap dipetakan ke grup 0 (bukan dibuang) agar gerbang U6
            // fail-closed memblokir ekspor sebelum pesanan diklaim sebagai exported.
            $orderItem = $item->orderItem;
            $ruleId = $orderItem instanceof PosOrderItem ? (int) $orderItem->tax_rule_id : 0;
            $dpp = $this->decimal($item->dpp_amount);
            $vat = $this->decimal($item->tax_amount);

            if ($ruleId <= 0 && bccomp($dpp, '0.00', 2) <= 0 && bccomp($vat, '0.00', 2) <= 0) {
                continue;
            }

            $allocations[$ruleId] ??= ['dpp' => '0.00', 'tax' => '0.00', 'retail' => []];
            $allocations[$ruleId]['dpp'] = bcadd($allocations[$ruleId]['dpp'], $dpp, 2);
            $allocations[$ruleId]['tax'] = bcadd($allocations[$ruleId]['tax'], $vat, 2);
            $allocations[$ruleId]['retail'] = $this->addRetailAmounts($allocations[$ruleId]['retail'], $orderItem?->product, $item);
        }

        if ($allocations !== []) {
            return $allocations;
        }

        return $this->allocateHeaderRefund($refund);
    }

    /**
     * Retur tanpa rincian item dialokasikan proporsional ke DPP item pesanan asal per aturan pajak.
     *
     * @return array<int, array{dpp: string, tax: string, retail: RetailAmounts}>
     */
    private function allocateHeaderRefund(PosRefund $refund): array
    {
        $order = $refund->order;

        if (! $order instanceof PosOrder) {
            return [];
        }

        $weights = [];
        $retailWeights = [];
        $totalWeight = '0.00';

        foreach ($order->items as $item) {
            $ruleId = (int) ($item->tax_rule_id ?? 0);
            $weight = $this->decimal($item->dpp_amount);

            if (bccomp($weight, '0.00', 2) <= 0) {
                continue;
            }

            $weights[$ruleId] = bcadd($weights[$ruleId] ?? '0.00', $weight, 2);
            $totalWeight = bcadd($totalWeight, $weight, 2);
            $retailWeights[$ruleId] = $this->addRetailAmounts($retailWeights[$ruleId] ?? [], $item->product, $item);
        }

        if ($weights === [] || bccomp($totalWeight, '0.00', 2) <= 0) {
            return [];
        }

        $allocations = [];
        $ruleIds = array_keys($weights);
        $lastIndex = array_key_last($ruleIds);
        $totalRefundDpp = $this->decimal($refund->dpp_amount);
        $totalRefundVat = $this->decimal($refund->tax_amount);
        $remainingDpp = $totalRefundDpp;
        $remainingVat = $totalRefundVat;

        foreach ($ruleIds as $index => $ruleId) {
            // Basis proporsi selalu nilai retur awal; sisa pembulatan jatuh ke grup terakhir.
            if ($index === $lastIndex) {
                $dpp = $remainingDpp;
                $vat = $remainingVat;
            } else {
                $dpp = BcMath::round(bcdiv(bcmul($totalRefundDpp, $weights[$ruleId], 8), $totalWeight, 8), 2);
                $vat = BcMath::round(bcdiv(bcmul($totalRefundVat, $weights[$ruleId], 8), $totalWeight, 8), 2);
                $remainingDpp = bcsub($remainingDpp, $dpp, 2);
                $remainingVat = bcsub($remainingVat, $vat, 2);
            }

            $allocations[$ruleId] = [
                'dpp' => $dpp,
                'tax' => $vat,
                'retail' => $this->scaleRetailAmounts($retailWeights[$ruleId], $dpp, $weights[$ruleId]),
            ];
        }

        return $allocations;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyGroup(int $ruleId): array
    {
        $rule = TaxRule::query()->find($ruleId);

        return [
            'tax_rule_id' => $ruleId,
            'tax_rule_approved' => $rule !== null && $rule->consultant_approved_at !== null,
            'tax_type' => $rule !== null ? (string) $rule->tax_type : 'ppn_output',
            'rate_percent_snapshot' => $rule !== null ? (string) $rule->rate_percent : '0.0000',
            'dpp_multiplier_snapshot' => $rule !== null ? (string) $rule->dpp_multiplier : '1.00000000',
            'order_count' => 0,
            'refund_count' => 0,
            'gross_dpp' => '0.00',
            'gross_vat' => '0.00',
            'refund_dpp' => '0.00',
            'refund_vat' => '0.00',
            'net_dpp' => '0.00',
            'net_vat' => '0.00',
            'carry_to_amendment_amount' => '0.00',
            'retail_lines' => [],
        ];
    }

    /**
     * Tambahkan harga jual sebelum PPN dan PPN satu baris ke barang (`A`) atau jasa (`B`).
     *
     * @param  RetailAmounts  $amounts
     * @return RetailAmounts
     */
    private function addRetailAmounts(array $amounts, ?Product $product, PosOrderItem|PosRefundItem $item): array
    {
        $goodService = $product === null || $product->isStockable() ? 'A' : 'B';
        $current = $amounts[$goodService] ?? ['selling_price' => '0.00', 'vat' => '0.00'];
        $vat = $this->decimal($item->tax_amount);

        $amounts[$goodService] = [
            'selling_price' => bcadd($current['selling_price'], bcsub($this->decimal($item->line_total), $vat, 2), 2),
            'vat' => bcadd($current['vat'], $vat, 2),
        ];

        return $amounts;
    }

    private function proportion(string $amount, string $part, string $whole): string
    {
        return bccomp($whole, '0', 2) === 1
            ? BcMath::round(bcdiv(bcmul($amount, $part, 8), $whole, 8), 2)
            : '0.00';
    }

    /**
     * @param  Builder<PosOrder>  $query
     */
    private function sumTaxAmount(Builder $query): string
    {
        $row = $query->selectRaw('COALESCE(SUM(tax_amount), 0) AS total')->first();

        return bcadd($this->decimal($row->total ?? '0'), '0', 2);
    }

    /**
     * @param  Builder<PosRefund>  $query
     */
    private function sumRefundTaxAmount(Builder $query): string
    {
        $row = $query->selectRaw('COALESCE(SUM(tax_amount), 0) AS total')->first();

        return bcadd($this->decimal($row->total ?? '0'), '0', 2);
    }

    private function decimal(mixed $value): string
    {
        if (is_int($value)) {
            return bcadd((string) $value, '0', 2);
        }

        return bcadd(is_string($value) && trim($value) !== '' ? trim($value) : '0', '0', 2);
    }
}

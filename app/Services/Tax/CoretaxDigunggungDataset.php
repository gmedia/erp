<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\PosRefundItem;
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
        return collect($this->aggregate(
            $batch->company_id !== null ? (int) $batch->company_id : null,
            (int) $batch->branch_id,
            (int) $batch->tax_period_year,
            (int) $batch->tax_period_month,
            (bool) $batch->is_simulation,
        )['rows']);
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
            $result = $this->aggregate(
                $batch->company_id !== null ? (int) $batch->company_id : null,
                (int) $batch->branch_id,
                (int) $batch->tax_period_year,
                (int) $batch->tax_period_month,
                false,
            );

            $rows = collect($result['rows']);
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

        $sptInPeriod = $this->sumTaxAmount(
            (clone $base)
                ->where('tax_period_year', $taxPeriodYear)
                ->where('tax_period_month', $taxPeriodMonth)
                ->where(fn (Builder $query): Builder => $query
                    ->whereDate('effective_posting_date', '<', $start)
                    ->orWhereDate('effective_posting_date', '>', $end)),
        );

        $glInPeriod = $this->sumTaxAmount(
            (clone $base)
                ->whereDate('effective_posting_date', '>=', $start)
                ->whereDate('effective_posting_date', '<=', $end)
                ->where(fn (Builder $query): Builder => $query
                    ->where('tax_period_year', '!=', $taxPeriodYear)
                    ->orWhere('tax_period_month', '!=', $taxPeriodMonth)),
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
        $orderQuery = $this->baseOrderQuery($companyId, $branchId)
            ->where('tax_period_year', $taxPeriodYear)
            ->where('tax_period_month', $taxPeriodMonth)
            ->when(! $includeExported, fn (Builder $query): Builder => $query->whereNull('coretax_export_batch_id'));

        $orderIds = (clone $orderQuery)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $groups = $this->grossGroups($orderIds);

        $refundQuery = PosRefund::query()
            ->with(['order.items', 'items.orderItem'])
            ->when($branchId !== null, fn (Builder $query): Builder => $query->where('branch_id', $branchId))
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->where('tax_period_year', $taxPeriodYear)
            ->where('tax_period_month', $taxPeriodMonth)
            ->whereNull('nota_retur_tax_invoice_id')
            ->whereHas('order', fn (Builder $query): Builder => $query
                ->where('tax_treatment', PosOrder::TAX_TREATMENT_DIGUNGGUNG))
            ->when(! $includeExported, fn (Builder $query): Builder => $query->whereNull('coretax_export_batch_id'));

        /** @var Collection<int, PosRefund> $refunds */
        $refunds = $refundQuery->get();

        foreach ($refunds as $refund) {
            $this->applyRefund($groups, $refund);
        }

        return [
            'rows' => array_values($groups),
            'order_ids' => $orderIds,
            'refund_ids' => $refunds->map(fn (PosRefund $refund): int => (int) $refund->getKey())->all(),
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
            ->whereNotNull('tax_rule_id')
            ->groupBy('tax_rule_id')
            ->selectRaw('tax_rule_id, COUNT(DISTINCT pos_order_id) AS order_count, COALESCE(SUM(dpp_amount), 0) AS total_dpp, COALESCE(SUM(tax_amount), 0) AS total_tax, MAX(dpp_multiplier_snapshot) AS multiplier_snapshot')
            ->get()
            ->map(fn (PosOrderItem $item): array => $item->toArray());

        $rules = TaxRule::query()
            ->whereIn('id', $rows->pluck('tax_rule_id')->map(fn ($id): int => (int) $id)->all())
            ->get()
            ->keyBy('id');

        $groups = [];

        foreach ($rows as $row) {
            $ruleId = (int) $row['tax_rule_id'];
            $rule = $rules->get($ruleId);
            $grossDpp = $this->decimal($row['total_dpp'] ?? '0');
            $grossVat = $this->decimal($row['total_tax'] ?? '0');
            $multiplier = $row['multiplier_snapshot'] ?? null;

            $groups[$ruleId] = [
                'tax_rule_id' => $ruleId,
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
            ];
        }

        return $groups;
    }

    /**
     * Kurangkan retur ke kelompok tarifnya; retur lintas masa hanya sampai DPP kelompok 0.
     *
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function applyRefund(array &$groups, PosRefund $refund): void
    {
        $allocations = $this->refundAllocations($refund);

        if ($allocations === []) {
            return;
        }

        $order = $refund->order;
        $crossPeriod = $order instanceof PosOrder
            && ((int) $order->tax_period_year !== (int) $refund->tax_period_year
                || (int) $order->tax_period_month !== (int) $refund->tax_period_month);

        foreach ($allocations as $ruleId => $amounts) {
            if (! isset($groups[$ruleId])) {
                $groups[$ruleId] = $this->emptyGroup($ruleId);
            }

            $group = &$groups[$ruleId];
            $remainingDpp = $group['net_dpp'];
            $refundDpp = $amounts['dpp'];
            $refundVat = $amounts['tax'];

            if (bccomp($remainingDpp, '0.00', 2) < 0) {
                $remainingDpp = '0.00';
            }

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

            $group['refund_count'] = (int) $group['refund_count'] + 1;
            $group['refund_dpp'] = bcadd($group['refund_dpp'], $appliedDpp, 2);
            $group['refund_vat'] = bcadd($group['refund_vat'], $appliedVat, 2);
            $group['net_dpp'] = bcsub($group['gross_dpp'], $group['refund_dpp'], 2);
            $group['net_vat'] = bcsub($group['gross_vat'], $group['refund_vat'], 2);

            // Retur lintas masa tidak boleh menghasilkan netto negatif meskipun ada pembulatan PPN.
            if (bccomp($group['net_dpp'], '0.00', 2) < 0) {
                $group['net_dpp'] = '0.00';
            }

            unset($group);
        }
    }

    /**
     * Alokasi DPP/PPN retur per `tax_rule_id`: rincian item bila ada, selain itu proporsional
     * terhadap DPP item pesanan asal (retur header-only / refund tunai).
     *
     * @return array<int, array{dpp: string, tax: string}>
     */
    private function refundAllocations(PosRefund $refund): array
    {
        $allocations = [];

        foreach (PosRefundItem::query()->where('pos_refund_id', $refund->getKey())->get() as $item) {
            $ruleId = (int) ($item->orderItem()->value('tax_rule_id') ?? 0);

            if ($ruleId <= 0) {
                continue;
            }

            $allocations[$ruleId] ??= ['dpp' => '0.00', 'tax' => '0.00'];
            $allocations[$ruleId]['dpp'] = bcadd($allocations[$ruleId]['dpp'], $this->decimal($item->dpp_amount), 2);
            $allocations[$ruleId]['tax'] = bcadd($allocations[$ruleId]['tax'], $this->decimal($item->tax_amount), 2);
        }

        if ($allocations !== []) {
            return $allocations;
        }

        return $this->allocateHeaderRefund($refund);
    }

    /**
     * Retur tanpa rincian item dialokasikan proporsional ke DPP item pesanan asal per aturan pajak.
     *
     * @return array<int, array{dpp: string, tax: string}>
     */
    private function allocateHeaderRefund(PosRefund $refund): array
    {
        $order = $refund->order()->first();

        if (! $order instanceof PosOrder) {
            return [];
        }

        $weights = [];
        $totalWeight = '0.00';

        foreach ($order->items()->get() as $item) {
            $ruleId = (int) ($item->tax_rule_id ?? 0);
            $weight = $this->decimal($item->dpp_amount);

            if ($ruleId <= 0 || bccomp($weight, '0.00', 2) <= 0) {
                continue;
            }

            $weights[$ruleId] = bcadd($weights[$ruleId] ?? '0.00', $weight, 2);
            $totalWeight = bcadd($totalWeight, $weight, 2);
        }

        if ($weights === [] || bccomp($totalWeight, '0.00', 2) <= 0) {
            return [];
        }

        $allocations = [];
        $ruleIds = array_keys($weights);
        $remainingDpp = $this->decimal($refund->dpp_amount);
        $remainingVat = $this->decimal($refund->tax_amount);

        foreach ($ruleIds as $index => $ruleId) {
            $isLast = $index === array_key_last($ruleIds);

            $dpp = $isLast
                ? $remainingDpp
                : BcMath::round(bcdiv(bcmul($remainingDpp, $weights[$ruleId], 8), $totalWeight, 8), 2);
            $vat = $isLast
                ? $remainingVat
                : BcMath::round(bcdiv(bcmul($remainingVat, $weights[$ruleId], 8), $totalWeight, 8), 2);

            $allocations[$ruleId] = ['dpp' => $dpp, 'tax' => $vat];
            $remainingDpp = bcsub($remainingDpp, $dpp, 2);
            $remainingVat = bcsub($remainingVat, $vat, 2);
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
        ];
    }

    /**
     * @param  Builder<PosOrder>  $query
     */
    private function sumTaxAmount(Builder $query): string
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

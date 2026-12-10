<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcComplianceMetrics;
use App\Models\TaxInvoice;
use App\Models\WithholdingTaxSlip;
use App\Services\BusinessHealthCheck\Concerns\ScopesBhcQueries;
use App\Support\Accounting\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Query subledger D6 Kepatuhan & Tata Kelola (BHC-PR3, #1211): dokumen pajak tertunggak, ketepatan bayar tagihan
 * pemasok, dan integritas buku besar. String DECIMAL + BCMath (tanpa float); semua filter ber-`company_id`/`branch_id`.
 */
final class BhcComplianceMetricsQuery
{
    use ScopesBhcQueries;

    /** Tagihan pemasok yang sah ditagih (bukan draft/dibatalkan/void). */
    private const BILL_STATUSES = ['confirmed', 'partially_paid', 'paid', 'overdue'];

    /**
     * @param  string|null  $trialBalanceDifference  selisih debit - kredit dari query buku besar single-pass (hanya valid
     *                                               pada laporan konsolidasi); null = hitung terpisah tingkat perusahaan
     */
    public function build(int $companyId, ?int $branchId, string $start, string $end, ?string $trialBalanceDifference = null): BhcComplianceMetrics
    {
        $monthStart = CarbonImmutable::parse($end)->startOfMonth()->toDateString();
        [$billsDue, $billsOnTime] = $this->billTimeliness($companyId, $branchId, $start, $end);
        $draftInvoices = $this->draftTaxInvoicesOverdue($companyId, $branchId, $end);
        $slips = $this->unremittedSlips($companyId, $branchId, $end);

        return new BhcComplianceMetrics(
            draftTaxInvoicesOverdue: $draftInvoices,
            unremittedWithholdingSlips: $slips,
            taxDocumentCount: $this->taxDocumentCount($companyId, $branchId, $end),
            billsDue: $billsDue,
            billsPaidOnTime: $billsOnTime,
            trialBalanceDifference: $trialBalanceDifference ?? $this->trialBalanceDifference($companyId, $end),
            priorDraftJournalEntries: $this->priorJournalCount($companyId, $branchId, $monthStart, true),
            priorJournalEntries: $this->priorJournalCount($companyId, $branchId, $monthStart, false),
        );
    }

    /**
     * Faktur Pajak berstatus draft yang akhir masa pajaknya (bulan/tahun) sudah lewat dari akhir periode analisis.
     */
    private function draftTaxInvoicesOverdue(int $companyId, ?int $branchId, string $end): int
    {
        $limit = CarbonImmutable::parse($end);

        $query = DB::table('tax_invoices as ti')
            ->join('branches as b', 'b.id', '=', 'ti.branch_id')
            ->where('ti.status', TaxInvoice::STATUS_DRAFT)
            ->whereRaw('(ti.tax_period_year * 12 + ti.tax_period_month) < ?', [$limit->year * 12 + $limit->month]);
        $this->scopeBranch($query, 'ti', 'b', $companyId, $branchId);

        return (int) $query->count();
    }

    /**
     * Bukti potong PPh yang dipotong (payable_withheld), berstatus draft/issued/allocated (belum disetor, bukan void), setelah jatuh tempo setor
     * (tanggal 10 bulan berikutnya masa pajak) terlewati pada akhir periode.
     */
    private function unremittedSlips(int $companyId, ?int $branchId, string $end): int
    {
        $query = DB::table('withholding_tax_slips as ws')
            ->join('branches as b', 'b.id', '=', 'ws.branch_id')
            ->where('ws.direction', WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD)
            ->whereIn('ws.status', [WithholdingTaxSlip::STATUS_DRAFT, WithholdingTaxSlip::STATUS_ISSUED, WithholdingTaxSlip::STATUS_ALLOCATED])
            ->whereRaw(
                "STR_TO_DATE(CONCAT(ws.tax_period_year, '-', ws.tax_period_month, '-01'), '%Y-%c-%d') + INTERVAL 1 MONTH + INTERVAL 9 DAY < ?",
                [$end],
            );
        $this->scopeBranch($query, 'ws', 'b', $companyId, $branchId);

        return (int) $query->count();
    }

    private function taxDocumentCount(int $companyId, ?int $branchId, string $end): int
    {
        $invoices = DB::table('tax_invoices as ti')
            ->join('branches as b', 'b.id', '=', 'ti.branch_id')
            ->where('ti.status', '!=', TaxInvoice::STATUS_CANCELLED)
            ->where('ti.tax_date', '<=', $end);
        $this->scopeBranch($invoices, 'ti', 'b', $companyId, $branchId);

        $slips = DB::table('withholding_tax_slips as ws')
            ->join('branches as b', 'b.id', '=', 'ws.branch_id')
            ->where('ws.status', '!=', WithholdingTaxSlip::STATUS_VOID)
            ->where('ws.slip_date', '<=', $end);
        $this->scopeBranch($slips, 'ws', 'b', $companyId, $branchId);

        return (int) $invoices->count() + (int) $slips->count();
    }

    /**
     * Tagihan pemasok jatuh tempo pada periode: tepat waktu bila lunas dan pelunasan terkonfirmasi terakhir
     * bertanggal <= jatuh tempo.
     *
     * @return array{0: int, 1: int}
     */
    private function billTimeliness(int $companyId, ?int $branchId, string $start, string $end): array
    {
        $query = DB::table('supplier_bills as sb')
            ->join('branches as b', 'b.id', '=', 'sb.branch_id')
            ->whereIn('sb.status', self::BILL_STATUSES)
            ->whereBetween('sb.due_date', [$start, $end]);
        $this->scopeBranch($query, 'sb', 'b', $companyId, $branchId);

        $row = $query
            ->selectRaw(
                "COUNT(*) AS due,
                COALESCE(SUM(CASE WHEN sb.status = 'paid' AND (
                    SELECT MAX(app.payment_date) FROM ap_payment_allocations apa
                    JOIN ap_payments app ON app.id = apa.ap_payment_id
                    WHERE apa.supplier_bill_id = sb.id AND app.status IN ('confirmed', 'reconciled')
                ) <= sb.due_date THEN 1 ELSE 0 END), 0) AS on_time",
            )
            ->first();

        return [(int) $row?->due, (int) $row?->on_time];
    }

    /**
     * Selisih total debit - kredit seluruh jurnal posted perusahaan s.d. akhir periode (neraca saldo; tingkat
     * perusahaan karena kliring antar cabang dapat sah tidak berimbang per cabang).
     */
    private function trialBalanceDifference(int $companyId, string $end): string
    {
        $row = DB::table('journal_entry_lines as tbl')
            ->join('journal_entries as je', 'je.id', '=', 'tbl.journal_entry_id')
            ->where('je.status', 'posted')
            ->where('je.company_id', $companyId)
            ->where(fn ($q) => $q->whereNull('je.reference')->orWhere('je.reference', 'not like', 'OPENING-FY-%'))
            ->where('je.entry_date', '<=', $end)
            ->selectRaw('COALESCE(SUM(tbl.debit), 0) AS debit, COALESCE(SUM(tbl.credit), 0) AS credit')
            ->first();

        return BcMath::round(bcsub((string) $row?->debit, (string) $row?->credit, 4), 2);
    }

    private function priorJournalCount(int $companyId, ?int $branchId, string $monthStart, bool $draftOnly): int
    {
        return (int) DB::table('journal_entries as je')
            ->where('je.company_id', $companyId)
            ->when($branchId !== null, fn (Builder $q) => $q->where(
                fn (Builder $inner) => $inner->where('je.branch_id', $branchId)
                    ->orWhere(fn (Builder $cross) => $cross->whereNull('je.branch_id')->whereExists(
                        fn (Builder $sub) => $sub->selectRaw('1')->from('journal_entry_lines as pjl')
                            ->whereColumn('pjl.journal_entry_id', 'je.id')->where('pjl.branch_id', $branchId),
                    )),
            ))
            ->when($draftOnly, fn (Builder $q) => $q->where('je.status', 'draft'))
            ->where('je.entry_date', '<', $monthStart)
            ->count();
    }
}

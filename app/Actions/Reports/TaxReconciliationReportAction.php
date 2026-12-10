<?php

namespace App\Actions\Reports;

use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Models\WithholdingTaxSlip;
use App\Services\Tax\CoretaxDigunggungDataset;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Rekonsiliasi SPT Masa (blueprint T1A §5.3, §6 T1A-PR6-E; T6C-POS-PR10 §5.4 Masalah 3).
 *
 * Seluruh penjumlahan memakai bcmath skala 2 agar tidak ada kesalahan pembulatan float.
 * Faktur & Nota Retur yang sudah diganti atau dibatalkan dikecualikan.
 *
 * Nilai yang dikembalikan per bagian:
 * - vat_output / vat_input : dpp, ppn, ppnbm bersih (faktur dikurangi nota retur)
 * - vat_output_digunggung  : agregasi PPN ritel POS (bruto, retur, netto) + selisih waktu GL vs SPT
 * - vat_summary            : net PPN masa dan posisi kurang/lebih/nihil
 * - withholding_summary    : rekap Bukti Potong per (direction, tax_type)
 * - gl_reconciliation      : selisih PPN faktur vs rincian pajak tax_document_lines
 */
class TaxReconciliationReportAction
{
    /**
     * @var list<string>
     */
    private const EXCLUDED_STATUSES = [TaxInvoice::STATUS_REPLACED, TaxInvoice::STATUS_CANCELLED];

    /**
     * @var list<string>
     */
    private const VAT_KINDS = [TaxInvoice::KIND_FAKTUR_PAJAK, TaxInvoice::KIND_FAKTUR_PENGGANTI];

    /**
     * @return array<string, mixed>
     */
    public function execute(?int $branchId, int $taxPeriodYear, int $taxPeriodMonth, ?int $companyId = null): array
    {
        $outputVat = $this->vatTotals($branchId, $taxPeriodYear, $taxPeriodMonth, TaxInvoice::DIRECTION_OUTPUT, $companyId);
        $inputVat = $this->vatTotals($branchId, $taxPeriodYear, $taxPeriodMonth, TaxInvoice::DIRECTION_INPUT, $companyId);

        $outputNet = $this->netOf($outputVat);
        $inputNet = $this->netOf($inputVat);
        $digunggung = $this->digunggungSummary($branchId, $taxPeriodYear, $taxPeriodMonth, $companyId);

        // PKP ritel: PPN keluaran Digunggung wajib ikut mengurangi PPN masukan supplier,
        // jika tidak laporan salah menyatakan lebih_bayar.
        $netPpnPayable = bcsub(bcadd($outputNet['ppn'], $digunggung['net_vat'], 2), $inputNet['ppn'], 2);

        return [
            'period' => ['tax_period_year' => $taxPeriodYear, 'tax_period_month' => $taxPeriodMonth],
            'branch_id' => $branchId,
            'vat_output' => $outputNet + ['count_by_status' => $outputVat['count_by_status']],
            'vat_input' => $inputNet + ['count_by_status' => $inputVat['count_by_status']],
            'vat_output_digunggung' => $digunggung,
            'vat_summary' => [
                'net_ppn_payable_idr' => $netPpnPayable,
                'position' => $this->position($netPpnPayable),
            ],
            'withholding_summary' => $this->withholdingSummary($branchId, $taxPeriodYear, $taxPeriodMonth, $companyId),
            'gl_reconciliation' => $this->glReconciliation($branchId, $taxPeriodYear, $taxPeriodMonth, $companyId),
        ];
    }

    /**
     * Agregasi PPN Keluaran Digunggung ritel POS untuk satu masa pajak, tanpa double-count
     * dengan Faktur Pajak B2B (hanya `pos_orders.tax_invoice_id IS NULL` yang dihitung).
     *
     * @return array<string, string>
     */
    private function digunggungSummary(?int $branchId, int $year, int $month, ?int $companyId): array
    {
        $dataset = app(CoretaxDigunggungDataset::class);
        $aggregate = $dataset->aggregate($companyId, $branchId, $year, $month, true);

        $grossDpp = '0.00';
        $grossVat = '0.00';
        $refundDpp = '0.00';
        $refundVat = '0.00';
        $netDpp = '0.00';
        $netVat = '0.00';
        $carry = '0.00';

        foreach ($aggregate['rows'] as $row) {
            $grossDpp = bcadd($grossDpp, (string) $row['gross_dpp'], 2);
            $grossVat = bcadd($grossVat, (string) $row['gross_vat'], 2);
            $refundDpp = bcadd($refundDpp, (string) $row['refund_dpp'], 2);
            $refundVat = bcadd($refundVat, (string) $row['refund_vat'], 2);
            $netDpp = bcadd($netDpp, (string) $row['net_dpp'], 2);
            $netVat = bcadd($netVat, (string) $row['net_vat'], 2);
            $carry = bcadd($carry, (string) $row['carry_to_amendment_amount'], 2);
        }

        return [
            'gross_dpp' => $grossDpp,
            'gross_vat' => $grossVat,
            'refund_dpp' => $refundDpp,
            'refund_vat' => $refundVat,
            'net_dpp' => $netDpp,
            'net_vat' => $netVat,
            'carry_to_amendment_amount' => $carry,
            ...$dataset->timingDifference($companyId, $branchId, $year, $month),
        ];
    }

    /**
     * Total faktur (faktur pajak + pengganti) dan nota retur untuk satu arah, dipisah agar
     * selisihnya dihitung di netOf().
     *
     * @return array{gross: array{dpp: string, ppn: string, ppnbm: string}, returns: array{dpp: string, ppn: string, ppnbm: string}, count_by_status: array<string, int>}
     */
    private function vatTotals(?int $branchId, int $year, int $month, string $direction, ?int $companyId): array
    {
        $invoices = $this->taxInvoiceQuery($branchId, $year, $month, $companyId)
            ->where('direction', $direction)
            ->whereIn('document_kind', self::VAT_KINDS);

        $returns = $this->taxInvoiceQuery($branchId, $year, $month, $companyId)
            ->where('direction', $direction)
            ->where('document_kind', TaxInvoice::KIND_NOTA_RETUR);

        $invoiceSum = $this->sumColumns($invoices);
        $returnSum = $this->sumColumns($returns);

        return [
            'gross' => $invoiceSum,
            'returns' => $returnSum,
            'count_by_status' => $this->countByStatus($invoices),
        ];
    }

    /**
     * @param  array{gross: array{dpp: string, ppn: string, ppnbm: string}, returns: array{dpp: string, ppn: string, ppnbm: string}, count_by_status: array<string, int>}  $totals
     * @return array{dpp: string, ppn: string, ppnbm: string}
     */
    private function netOf(array $totals): array
    {
        return [
            'dpp' => bcsub($totals['gross']['dpp'], $totals['returns']['dpp'], 2),
            'ppn' => bcsub($totals['gross']['ppn'], $totals['returns']['ppn'], 2),
            'ppnbm' => bcsub($totals['gross']['ppnbm'], $totals['returns']['ppnbm'], 2),
        ];
    }

    /**
     * @return array{dpp: string, ppn: string, ppnbm: string}
     */
    private function sumColumns(Builder $query): array
    {
        $row = (clone $query)
            ->selectRaw('COALESCE(SUM(dpp_idr), 0) AS dpp, COALESCE(SUM(ppn_idr), 0) AS ppn, COALESCE(SUM(ppnbm_idr), 0) AS ppnbm')
            ->first();

        // Kolom decimal dibaca sebagai string oleh driver DB; tidak di-cast ke float agar bcmath tetap presisi.
        return [
            'dpp' => bcadd((string) ($row->dpp ?? '0'), '0', 2),
            'ppn' => bcadd((string) ($row->ppn ?? '0'), '0', 2),
            'ppnbm' => bcadd((string) ($row->ppnbm ?? '0'), '0', 2),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function countByStatus(Builder $query): array
    {
        return (clone $query)
            ->select('status', DB::raw('COUNT(*) AS total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    /**
     * Kurang bayar bila net PPN > 0, lebih bayar bila < 0, nihil bila 0.
     */
    private function position(string $netPpnPayable): string
    {
        return match (bccomp($netPpnPayable, '0', 2)) {
            1 => 'kurang_bayar',
            -1 => 'lebih_bayar',
            default => 'nihil',
        };
    }

    /**
     * Rekap Bukti Potong per (arah, jenis pajak). Agregasi lintas tabel memakai query builder
     * agar setiap baris berupa objek generik, bukan model, dan tidak menebak atribut alias.
     *
     * @return list<array{direction: string, tax_type: string, slip_count: int, total_dpp_amount: string, total_withholding_idr: string}>
     */
    private function withholdingSummary(?int $branchId, int $year, int $month, ?int $companyId): array
    {
        $rows = DB::table('withholding_tax_slips')
            ->join('tax_rules', 'tax_rules.id', '=', 'withholding_tax_slips.tax_rule_id')
            ->when($branchId !== null, fn ($q) => $q->where('withholding_tax_slips.branch_id', $branchId))
            ->tap(fn ($q) => CompanyQueryScope::applyColumn($q, 'withholding_tax_slips.company_id', $companyId))
            ->where('withholding_tax_slips.tax_period_year', $year)
            ->where('withholding_tax_slips.tax_period_month', $month)
            ->where('withholding_tax_slips.status', '!=', WithholdingTaxSlip::STATUS_VOID)
            ->groupBy('withholding_tax_slips.direction', 'tax_rules.tax_type')
            ->orderBy('withholding_tax_slips.direction')
            ->orderBy('tax_rules.tax_type')
            ->get([
                'withholding_tax_slips.direction AS direction',
                'tax_rules.tax_type AS tax_type',
                DB::raw('COUNT(*) AS slip_count'),
                DB::raw('COALESCE(SUM(withholding_tax_slips.dpp_amount), 0) AS total_dpp_amount'),
                DB::raw('COALESCE(SUM(withholding_tax_slips.withholding_amount_idr), 0) AS total_withholding_idr'),
            ]);

        return $rows->map(fn ($row): array => [
            'direction' => (string) $row->direction,
            'tax_type' => (string) $row->tax_type,
            'slip_count' => (int) $row->slip_count,
            'total_dpp_amount' => bcadd((string) $row->total_dpp_amount, '0', 2),
            'total_withholding_idr' => bcadd((string) $row->total_withholding_idr, '0', 2),
        ])->values()->all();
    }

    /**
     * Bandingkan PPN faktur dengan rincian pajak non-withholding untuk dokumen sumber yang sama.
     *
     * @return array<string, mixed>
     */
    private function glReconciliation(?int $branchId, int $year, int $month, ?int $companyId): array
    {
        $invoices = TaxInvoice::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->when($branchId !== null, fn (Builder $q): Builder => $q->where('branch_id', $branchId))
            ->where('tax_period_year', $year)
            ->where('tax_period_month', $month)
            ->whereIn('document_kind', self::VAT_KINDS)
            ->whereNotIn('status', self::EXCLUDED_STATUSES)
            ->get(['id', 'branch_id', 'direction', 'source_type', 'source_id', 'ppn_idr']);

        // PPN dokumen dijumlahkan untuk setiap faktur aktif (faktur terpisah atas sumber yang sama tetap dihitung),
        // sedangkan rincian pajak hanya diambil sekali per tuple (arah, cabang, sumber) agar tidak digandakan.
        $documentTotals = ['output' => '0.00', 'input' => '0.00'];
        $lineTotals = ['output' => '0.00', 'input' => '0.00'];
        $seen = [];

        foreach ($invoices as $invoice) {
            $documentTotals[$invoice->direction] = bcadd($documentTotals[$invoice->direction], bcadd((string) $invoice->ppn_idr, '0', 2), 2);

            $key = implode('|', [$invoice->direction, $invoice->branch_id, $invoice->source_type, $invoice->source_id]);

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $lineTotals[$invoice->direction] = bcadd($lineTotals[$invoice->direction], $this->lineTaxTotal($invoice, $invoice->direction), 2);
        }

        return [
            'variance_ppn_output_idr' => bcsub($documentTotals['output'], $lineTotals['output'], 2),
            'variance_ppn_input_idr' => bcsub($documentTotals['input'], $lineTotals['input'], 2),
        ];
    }

    /**
     * Total PPN (bukan PPnBM) rincian pajak non-withholding untuk satu sumber dan cabangnya.
     */
    private function lineTaxTotal(TaxInvoice $invoice, string $direction): string
    {
        $taxType = $direction === TaxInvoice::DIRECTION_OUTPUT ? 'ppn_output' : 'ppn_input';

        $row = TaxDocumentLine::query()
            ->where('branch_id', $invoice->branch_id)
            ->where('taxable_type', $invoice->source_type)
            ->where('taxable_id', $invoice->source_id)
            ->where('tax_type', $taxType)
            ->where('is_withholding', false)
            ->selectRaw('COALESCE(SUM(tax_amount_idr), 0) AS total')
            ->first();

        return bcadd((string) ($row->total ?? '0'), '0', 2);
    }

    private function taxInvoiceQuery(?int $branchId, int $year, int $month, ?int $companyId): Builder
    {
        return TaxInvoice::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->when($branchId !== null, fn (Builder $q): Builder => $q->where('branch_id', $branchId))
            ->where('tax_period_year', $year)
            ->where('tax_period_month', $month)
            ->whereNotIn('status', self::EXCLUDED_STATUSES);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Services\BusinessHealthCheck\Concerns\BuildsBhcIndicators;

/**
 * D6 Kepatuhan & Tata Kelola (BHC-PR3, #1211; bobot dimensi 15%): PAT-01..03, BCMath murni tanpa float.
 */
final class ComplianceDimensionCalculator
{
    use BuildsBhcIndicators;

    public const KEY = 'compliance';

    public const DEFAULT_WEIGHT_PCT = '15.00';

    public function calculate(BhcMetricSnapshot $s): BhcDimensionResult
    {
        return BhcDimensionResult::fromIndicators(self::KEY, self::DEFAULT_WEIGHT_PCT, [
            $this->taxCompliance($s),
            $this->ledgerIntegrity($s),
            $this->reconciliationCoverage($s),
        ]);
    }

    private function taxCompliance(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $c = $s->compliance;
        $hasDocs = $c->taxDocumentCount > 0;
        $hasBills = $c->billsDue > 0;
        if (! $hasDocs && ! $hasBills) {
            return $this->notApplicable('PAT-01', self::KEY, '35.00', 'count', 'no_tax_documents_or_bills');
        }

        $overdueDocs = $c->draftTaxInvoicesOverdue + $c->unremittedWithholdingSlips;
        $meta = ['draft_tax_invoices_overdue' => $c->draftTaxInvoicesOverdue, 'unremitted_withholding_slips' => $c->unremittedWithholdingSlips];
        $status = null;
        if ($hasDocs) {
            $status = match (true) {
                $overdueDocs === 0 => BhcIndicatorResult::STATUS_VERY_HEALTHY,
                $overdueDocs <= 2 => BhcIndicatorResult::STATUS_NEEDS_ATTENTION,
                $overdueDocs <= 5 => BhcIndicatorResult::STATUS_WATCH,
                default => BhcIndicatorResult::STATUS_CRITICAL,
            };
        }
        if ($hasBills) {
            $onTimePct = $this->ratio((string) $c->billsPaidOnTime, (string) $c->billsDue, '100') ?? '0.00';
            $billStatus = $this->higherIsBetter($onTimePct, ['98', '95', '85', '70']);
            $status = $status === null ? $billStatus : $this->worseOf($status, $billStatus);
            $meta['bills_on_time_pct'] = $onTimePct;
        }

        return $this->indicator('PAT-01', self::KEY, '35.00', (string) $status, (string) $overdueDocs, 'count', $meta);
    }

    private function ledgerIntegrity(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $c = $s->compliance;
        if (! $s->hasLedgerData && $c->priorJournalEntries === 0) {
            return $this->notApplicable('PAT-02', self::KEY, '40.00', 'count', 'no_ledger_data');
        }

        $balanced = bccomp($this->abs($c->trialBalanceDifference), '0', 2) === 0;
        // Penutupan M-1 baru relevan bila sudah ada jurnal sebelum bulan analisis.
        $closedOk = $s->previousMonthClosed || $c->priorJournalEntries === 0;
        $draftOk = $c->priorDraftJournalEntries === 0;
        $failures = (int) ! $draftOk + (int) ! $closedOk;

        $status = match (true) {
            ! $balanced => BhcIndicatorResult::STATUS_CRITICAL,
            $failures === 0 => BhcIndicatorResult::STATUS_VERY_HEALTHY,
            $failures === 1 => BhcIndicatorResult::STATUS_NEEDS_ATTENTION,
            default => BhcIndicatorResult::STATUS_WATCH,
        };

        return $this->indicator('PAT-02', self::KEY, '40.00', $status, $c->trialBalanceDifference, 'currency', [
            'prior_draft_journal_entries' => $c->priorDraftJournalEntries,
            'previous_month_closed' => $s->previousMonthClosed,
        ]);
    }

    private function reconciliationCoverage(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if ($s->cashAccountsTotal <= 0) {
            return $this->notApplicable('PAT-03', self::KEY, '25.00', 'percent', 'no_cash_accounts');
        }

        $pct = $this->ratio((string) $s->cashAccountsReconciled, (string) $s->cashAccountsTotal, '100') ?? '0.00';
        if (bccomp($pct, '100', 2) > 0) {
            $pct = '100.00';
        }

        return $this->indicator('PAT-03', self::KEY, '25.00', $this->higherIsBetter($pct, ['100', '80', '50', '25']), $pct, 'percent', [
            'cash_accounts_total' => $s->cashAccountsTotal,
            'cash_accounts_reconciled' => $s->cashAccountsReconciled,
        ]);
    }
}

<?php

namespace App\Actions\Leases;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\AccountingBook;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\LeaseContract;
use App\Models\LeaseSchedule;
use App\Models\LeaseScheduleJournal;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Posting akrual periodik sewa PSAK 73 / IFRS 16 (T9A-PR7, #1682).
 *
 * - Sewa exempt: sewa garis lurus Dr beban sewa fiskal / Cr kliring sewa (STATUTORY).
 * - Sewa dikapitalisasi: bunga + pokok liabilitas (moneter, mengikuti kurs penyelesaian
 *   PSAK 10) dan penyusutan ROU (non-moneter, kurs commencement historis).
 * - Bila buku `TAX` ekstensi aktif dengan perlakuan operasi garis lurus, jurnal delta
 *   dicerminkan ke `book_code = TAX` tanpa menyentuh akun kliring sewa sehingga
 *   gabungan STATUTORY + TAX tepat Dr Beban Sewa Fiskal / Cr Kliring Sewa.
 */
class PostLeasePeriodicAccrualAction
{
    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
    ) {}

    public function execute(
        LeaseSchedule $schedule,
        ?string $settlementExchangeRate = null,
        ?int $fxGainLossAccountId = null,
        mixed ...$options,
    ): LeaseSchedule {
        $normalizedOptions = [];
        foreach ($options as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            $normalizedOptions[strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $key))] = $value;
        }

        if ($settlementExchangeRate === null && isset($normalizedOptions['settlement_exchange_rate'])) {
            $settlementExchangeRate = (string) $normalizedOptions['settlement_exchange_rate'];
        }

        if ($fxGainLossAccountId === null) {
            $fxOption = $normalizedOptions['fx_gain_loss_account_id'] ?? $normalizedOptions['fx_account_id'] ?? null;
            if ($fxOption !== null) {
                $fxGainLossAccountId = (int) $fxOption;
            }
        }

        return DB::transaction(function () use ($schedule, $settlementExchangeRate, $fxGainLossAccountId): LeaseSchedule {
            /** @var LeaseSchedule $locked */
            $locked = LeaseSchedule::query()->lockForUpdate()->findOrFail($schedule->id);

            /** @var LeaseContract $contract */
            $contract = LeaseContract::query()->lockForUpdate()->findOrFail($locked->lease_contract_id);

            if ($locked->status === LeaseSchedule::STATUS_POSTED) {
                throw ApiErrorException::translated(422, 'lease.already_posted', 'lease.already_posted');
            }

            if ($contract->status !== LeaseContract::STATUS_ACTIVE) {
                throw ApiErrorException::translated(422, 'lease.invalid_status_transition', 'lease.invalid_status_transition');
            }

            if ($locked->status !== LeaseSchedule::STATUS_SCHEDULED) {
                throw ApiErrorException::translated(422, 'lease.invalid_status_transition', 'lease.invalid_status_transition');
            }

            $entryDate = $locked->due_date->toDateString();
            $this->assertPeriodOpen($contract, $entryDate);

            if ($contract->isExempt()) {
                $this->postExemptPeriod($locked, $contract, $entryDate);
                $this->finalizePeriod($locked, $contract);

                return $locked->refresh();
            }

            $this->postCapitalizedPeriod($locked, $contract, $entryDate, $settlementExchangeRate, $fxGainLossAccountId);
            $this->finalizePeriod($locked, $contract);

            return $locked->refresh();
        });
    }

    private function postExemptPeriod(LeaseSchedule $schedule, LeaseContract $contract, string $entryDate): void
    {
        $memo = $this->periodMemo($contract, $schedule);
        $paymentFunctional = (string) $schedule->payment_functional;
        $expenseAccountId = $contract->fiscal_rent_expense_account_id ?? $contract->depreciation_expense_account_id;
        $branchId = (int) $contract->branch_id;

        $lines = [];
        $this->addLine($lines, $expenseAccountId, $paymentFunctional, $memo, $branchId);
        $this->addLine($lines, $contract->rent_clearing_account_id, bcsub('0', $paymentFunctional, 2), $memo, $branchId);

        $journal = $this->postJournal($contract, $schedule, $entryDate, $memo, $lines);
        $this->recordPivot($schedule, $contract, $journal, AccountingBook::CODE_STATUTORY);
    }

    private function postCapitalizedPeriod(
        LeaseSchedule $schedule,
        LeaseContract $contract,
        string $entryDate,
        ?string $settlementExchangeRate,
        ?int $fxGainLossAccountId,
    ): void {
        $memo = $this->periodMemo($contract, $schedule);
        $branchId = (int) $contract->branch_id;
        $carryingRate = bcadd((string) $contract->exchange_rate, '0', 6);
        $settlementRate = $settlementExchangeRate !== null && trim($settlementExchangeRate) !== ''
            ? bcadd(trim($settlementExchangeRate), '0', 6)
            : $carryingRate;
        $isFxSettlement = bccomp($settlementRate, $carryingRate, 6) !== 0;

        $paymentFunctional = (string) $schedule->payment_functional;
        $interestFunctional = (string) $schedule->interest_functional;
        $principalFunctional = (string) $schedule->principal_functional;
        $fxDifference = null;
        $fxAccountId = null;

        if ($isFxSettlement) {
            $paymentFunctional = $this->toFunctional((string) $schedule->payment_amount, $settlementRate);
            $interestFunctional = $this->toFunctional((string) $schedule->interest_amount, $settlementRate);
            $principalFunctional = (string) $schedule->principal_functional;

            $fxFormula = $this->toFunctional(
                (string) $schedule->principal_reduction,
                bcsub($settlementRate, $carryingRate, 6),
            );
            // Selisih pembulatan 0,01 diserap baris FX agar Dr === Cr.
            $balanceDifference = bcsub(
                bcsub(bcsub($paymentFunctional, $interestFunctional, 2), $principalFunctional, 2),
                $fxFormula,
                2,
            );
            $fxDifference = bcadd($fxFormula, $balanceDifference, 2);
            $fxAccountId = $fxGainLossAccountId ?? $contract->interest_expense_account_id;
        } else {
            $balanceDifference = bcsub($paymentFunctional, bcadd($interestFunctional, $principalFunctional, 2), 2);
            if (bccomp($balanceDifference, '0', 2) !== 0) {
                $principalFunctional = bcadd($principalFunctional, $balanceDifference, 2);
            }
        }

        $rouDepreciation = (string) $schedule->rou_depreciation_functional;
        $lines = [];
        $this->addLine($lines, $contract->interest_expense_account_id, $interestFunctional, $memo, $branchId);
        $this->addLine($lines, $contract->liability_account_id, $principalFunctional, $memo, $branchId);
        if ($fxDifference !== null) {
            $this->addLine($lines, $fxAccountId, $fxDifference, $memo, $branchId);
        }
        $this->addLine($lines, $contract->rent_clearing_account_id, bcsub('0', $paymentFunctional, 2), $memo, $branchId);
        $this->addLine($lines, $contract->depreciation_expense_account_id, $rouDepreciation, $memo, $branchId);
        $this->addLine($lines, $contract->accum_depr_account_id, bcsub('0', $rouDepreciation, 2), $memo, $branchId);

        $journal = $this->postJournal($contract, $schedule, $entryDate, $memo, $lines);
        $this->recordPivot($schedule, $contract, $journal, AccountingBook::CODE_STATUTORY);

        if ($this->shouldPostTaxDelta($contract)) {
            $rentClearingId = $contract->rent_clearing_account_id;
            $taxLines = [];

            foreach ($lines as $line) {
                if ($rentClearingId !== null && (int) $line['account_id'] === (int) $rentClearingId) {
                    continue;
                }

                $taxLines[] = [
                    'account_id' => $line['account_id'],
                    'branch_id' => $line['branch_id'],
                    'debit' => $line['credit'],
                    'credit' => $line['debit'],
                    'memo' => $line['memo'],
                ];
            }

            $this->addLine(
                $taxLines,
                $contract->fiscal_rent_expense_account_id,
                $paymentFunctional,
                $memo . ' (TAX extension)',
                $branchId,
            );

            $taxJournal = $this->postJournal(
                $contract,
                $schedule,
                $entryDate,
                $memo . ' (TAX extension)',
                $taxLines,
                'TAX-JV-',
                AccountingBook::CODE_TAX,
            );
            $this->recordPivot($schedule, $contract, $taxJournal, AccountingBook::CODE_TAX);
        }
    }

    private function finalizePeriod(LeaseSchedule $schedule, LeaseContract $contract): void
    {
        $schedule->update(['status' => LeaseSchedule::STATUS_POSTED]);

        $hasRemainingScheduled = LeaseSchedule::query()
            ->where('lease_contract_id', $contract->id)
            ->where('status', LeaseSchedule::STATUS_SCHEDULED)
            ->exists();

        if (! $hasRemainingScheduled) {
            $contract->update(['status' => LeaseContract::STATUS_COMPLETED]);
        }
    }

    private function postJournal(
        LeaseContract $contract,
        LeaseSchedule $schedule,
        string $entryDate,
        string $description,
        array $lines,
        string $entryNumberPrefix = 'JV-',
        ?string $bookCode = null,
    ): JournalEntry {
        $journal = $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $contract->contract_number . '-P' . $schedule->period_number,
            'description' => $description,
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => LeaseContract::class,
            'source_id' => $contract->id,
            'company_id' => $contract->company_id,
            'branch_id' => $contract->branch_id,
            'entry_number_prefix' => $entryNumberPrefix,
            'lines' => $lines,
        ]);

        if ($bookCode !== null && $journal->book_code !== $bookCode) {
            $journal->forceFill(['book_code' => $bookCode])->saveQuietly();
        }

        return $journal;
    }

    private function recordPivot(
        LeaseSchedule $schedule,
        LeaseContract $contract,
        JournalEntry $journal,
        string $bookCode,
    ): void {
        LeaseScheduleJournal::query()->create([
            'lease_schedule_id' => $schedule->id,
            'lease_contract_id' => $contract->id,
            'company_id' => $contract->company_id,
            'journal_entry_id' => $journal->id,
            'book_code' => $bookCode,
            'posting_stage' => LeaseScheduleJournal::STAGE_PERIODIC_ACCRUAL,
        ]);
    }

    private function shouldPostTaxDelta(LeaseContract $contract): bool
    {
        if ($contract->tax_book_treatment !== LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE) {
            return false;
        }

        if ($contract->fiscal_rent_expense_account_id === null) {
            return false;
        }

        return AccountingBook::query()
            ->where('company_id', $contract->company_id)
            ->where('code', AccountingBook::CODE_TAX)
            ->where('ledger_mode', AccountingBook::MODE_EXTENSION)
            ->where('is_active', true)
            ->exists();
    }

    private function assertPeriodOpen(LeaseContract $contract, string $entryDate): void
    {
        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $entryDate)
            ->where('end_date', '>=', $entryDate)
            ->first();

        if ($fiscalYear === null) {
            return;
        }

        if (! $fiscalYear->isOpen()) {
            throw ApiErrorException::translated(422, 'lease.period_locked', 'lease.period_locked');
        }

        try {
            $this->periodGuard->execute((int) $fiscalYear->id, $entryDate, (int) $contract->company_id, (int) $contract->branch_id);
        } catch (ValidationException) {
            throw ApiErrorException::translated(422, 'lease.period_locked', 'lease.period_locked');
        }
    }

    private function periodMemo(LeaseContract $contract, LeaseSchedule $schedule): string
    {
        return 'Lease periodic accrual ' . $contract->contract_number . ' period ' . $schedule->period_number;
    }

    private function toFunctional(string $amount, string $rate): string
    {
        return BcMath::round(bcmul($amount, $rate, 8), 2);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function addLine(array &$lines, ?int $accountId, string $signedDebit, string $memo, int $branchId): void
    {
        $amount = BcMath::round($signedDebit, 2);

        if (bccomp($amount, '0.00', 2) === 0) {
            return;
        }

        if ($accountId === null) {
            throw ValidationException::withMessages([
                'account_id' => 'A lease posting account is not configured.',
            ]);
        }

        $isDebit = bccomp($amount, '0', 2) > 0;
        $absolute = $isDebit ? $amount : bcsub('0', $amount, 2);

        $lines[] = [
            'account_id' => $accountId,
            'branch_id' => $branchId,
            'debit' => $isDebit ? $absolute : '0.00',
            'credit' => $isDebit ? '0.00' : $absolute,
            'memo' => $memo,
        ];
    }
}

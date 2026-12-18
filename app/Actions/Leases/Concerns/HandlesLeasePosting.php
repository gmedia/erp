<?php

namespace App\Actions\Leases\Concerns;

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
use Illuminate\Validation\ValidationException;

/**
 * Helper bersama untuk posting jurnal sewa PSAK 73 (T9A-PR7, #1682).
 */
trait HandlesLeasePosting
{
    /**
     * @param  list<array<string, mixed>>  $lines
     */
    protected function postLeaseJournal(
        CreateJournalEntryAction $createJournalEntry,
        LeaseContract $contract,
        string $reference,
        string $entryDate,
        string $description,
        array $lines,
        string $entryNumberPrefix = 'JV-',
        ?string $bookCode = null,
    ): JournalEntry {
        $journal = $createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $reference,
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

    protected function recordLeasePivot(
        LeaseContract $contract,
        ?LeaseSchedule $schedule,
        JournalEntry $journal,
        string $bookCode,
        string $postingStage,
    ): void {
        LeaseScheduleJournal::query()->create([
            'lease_schedule_id' => $schedule?->id,
            'lease_contract_id' => $contract->id,
            'company_id' => $contract->company_id,
            'journal_entry_id' => $journal->id,
            'book_code' => $bookCode,
            'posting_stage' => $postingStage,
        ]);
    }

    protected function shouldPostTaxExtension(LeaseContract $contract, bool $requireFiscalRentAccount): bool
    {
        if ($contract->tax_book_treatment !== LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE) {
            return false;
        }

        if ($requireFiscalRentAccount && $contract->fiscal_rent_expense_account_id === null) {
            return false;
        }

        return AccountingBook::query()
            ->where('company_id', $contract->company_id)
            ->where('code', AccountingBook::CODE_TAX)
            ->where('ledger_mode', AccountingBook::MODE_EXTENSION)
            ->where('is_active', true)
            ->exists();
    }

    protected function assertLeasePeriodOpen(
        AssertPeriodOpenForPostingAction $periodGuard,
        LeaseContract $contract,
        string $entryDate,
    ): void {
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
            $periodGuard->execute((int) $fiscalYear->id, $entryDate, (int) $contract->company_id, (int) $contract->branch_id);
        } catch (ValidationException) {
            throw ApiErrorException::translated(422, 'lease.period_locked', 'lease.period_locked');
        }
    }

    protected function toLeaseFunctional(string $amount, string $rate): string
    {
        return BcMath::round(bcmul($amount, $rate, 8), 2);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    protected function addLeaseLine(array &$lines, ?int $accountId, string $signedDebit, string $memo, int $branchId): void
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

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    protected function mirrorLeaseLines(array $lines): array
    {
        return array_map(fn (array $line): array => [
            'account_id' => $line['account_id'],
            'branch_id' => $line['branch_id'],
            'debit' => $line['credit'],
            'credit' => $line['debit'],
            'memo' => $line['memo'],
        ], $lines);
    }

    /**
     * @param  list<array{
     *     period_number: int,
     *     due_date: string,
     *     opening_liability: string,
     *     payment_amount: string,
     *     interest_amount: string,
     *     principal_reduction: string,
     *     closing_liability: string,
     *     rou_depreciation_amount: string,
     *     closing_rou_nbv: string,
     *     payment_functional: string,
     *     interest_functional: string,
     *     principal_functional: string,
     *     rou_depreciation_functional: string,
     *     closing_rou_nbv_functional: string
     * }>  $scheduleRows
     */
    protected function storeLeaseSchedules(LeaseContract $contract, int $contractVersion, array $scheduleRows): void
    {
        foreach ($scheduleRows as $row) {
            LeaseSchedule::query()->create([
                'lease_contract_id' => $contract->id,
                'company_id' => $contract->company_id,
                'contract_version' => $contractVersion,
                'period_number' => $row['period_number'],
                'due_date' => $row['due_date'],
                'opening_liability' => $row['opening_liability'],
                'payment_amount' => $row['payment_amount'],
                'interest_amount' => $row['interest_amount'],
                'principal_reduction' => $row['principal_reduction'],
                'closing_liability' => $row['closing_liability'],
                'rou_depreciation_amount' => $row['rou_depreciation_amount'],
                'closing_rou_nbv' => $row['closing_rou_nbv'],
                'payment_functional' => $row['payment_functional'],
                'interest_functional' => $row['interest_functional'],
                'principal_functional' => $row['principal_functional'],
                'rou_depreciation_functional' => $row['rou_depreciation_functional'],
                'closing_rou_nbv_functional' => $row['closing_rou_nbv_functional'],
                'status' => LeaseSchedule::STATUS_SCHEDULED,
            ]);
        }
    }
}

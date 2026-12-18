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
use App\Services\Leases\LeasePresentValueCalculator;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Posting commencement sewa PSAK 73 / IFRS 16 (T9A-PR7, #1682).
 *
 * Menghitung ulang PV dan jadwal, menyimpan nilai awal kontrak, membuat jadwal
 * periode, lalu memposting jurnal commencement dalam mata uang fungsional.
 * Bila buku `TAX` ekstensi aktif dengan perlakuan sewa operasi garis lurus,
 * jurnal delta cermin diposting ke `book_code = TAX`.
 */
class PostLeaseCommencementAction
{
    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly LeasePresentValueCalculator $calculator,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
    ) {}

    public function execute(LeaseContract $contract): LeaseContract
    {
        return DB::transaction(function () use ($contract): LeaseContract {
            /** @var LeaseContract $locked */
            $locked = LeaseContract::query()->lockForUpdate()->findOrFail($contract->id);

            if ($locked->is_short_term_exempt || $locked->is_low_value_exempt) {
                throw ApiErrorException::translated(422, 'lease.exempt_cannot_capitalize', 'lease.exempt_cannot_capitalize');
            }

            if ($locked->status !== LeaseContract::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'lease.not_draft', 'lease.not_draft');
            }

            $entryDate = $locked->commencement_date->toDateString();
            $this->assertPeriodOpen($locked, $entryDate);

            $result = $this->calculator->calculate([
                'term_months' => $locked->term_months,
                'payment_timing' => $locked->payment_timing,
                'monthly_payment_amount' => $locked->monthly_payment_amount,
                'annual_ibr_percent' => $locked->annual_ibr_percent,
                'initial_direct_cost' => $locked->initial_direct_cost,
                'restoration_provision' => $locked->restoration_provision,
                'residual_guarantee' => $locked->residual_guarantee,
                'exchange_rate' => $locked->exchange_rate,
                'commencement_date' => $entryDate,
                'is_short_term_exempt' => false,
                'is_low_value_exempt' => false,
            ]);

            $locked->update([
                'initial_liability_amount' => $result['initial_liability_amount'],
                'initial_rou_amount' => $result['initial_rou_amount'],
                'initial_liability_functional' => $result['initial_liability_functional'],
                'initial_rou_functional' => $result['initial_rou_functional'],
                'status' => LeaseContract::STATUS_ACTIVE,
            ]);

            LeaseSchedule::query()
                ->where('lease_contract_id', $locked->id)
                ->where('status', LeaseSchedule::STATUS_SCHEDULED)
                ->delete();

            foreach ($result['schedule'] as $row) {
                LeaseSchedule::query()->create([
                    'lease_contract_id' => $locked->id,
                    'company_id' => $locked->company_id,
                    'contract_version' => (int) $locked->version,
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

            $rate = (string) $locked->exchange_rate;
            $liabilityFunctional = (string) $result['initial_liability_functional'];
            $idcFunctional = $this->toFunctional((string) $locked->initial_direct_cost, $rate);
            $restorationFunctional = $this->toFunctional((string) $locked->restoration_provision, $rate);
            // ROU debit disamakan dengan total kredit agar selisih pembulatan FX 0,01 tidak membuat jurnal timpang.
            $rouFunctional = bcadd(bcadd($liabilityFunctional, $idcFunctional, 2), $restorationFunctional, 2);

            $memo = 'Lease commencement ' . $locked->contract_number;
            $lines = [];
            $this->addLine($lines, $locked->rou_account_id, $rouFunctional, $memo, (int) $locked->branch_id);
            $this->addLine($lines, $locked->liability_account_id, bcsub('0', $liabilityFunctional, 2), $memo, (int) $locked->branch_id);

            if (bccomp((string) $locked->initial_direct_cost, '0', 2) > 0) {
                $this->addLine($lines, $locked->rent_clearing_account_id, bcsub('0', $idcFunctional, 2), $memo, (int) $locked->branch_id);
            }

            if (bccomp((string) $locked->restoration_provision, '0', 2) > 0) {
                $restorationAccountId = $locked->restoration_provision_account_id ?? $locked->rent_clearing_account_id;
                $this->addLine($lines, $restorationAccountId, bcsub('0', $restorationFunctional, 2), $memo, (int) $locked->branch_id);
            }

            $statutoryJournal = $this->postJournal($locked, $entryDate, $memo, $lines);
            $this->recordPivot($locked, null, $statutoryJournal, AccountingBook::CODE_STATUTORY, LeaseScheduleJournal::STAGE_COMMENCEMENT);

            if ($this->shouldPostTaxDelta($locked)) {
                $taxJournal = $this->postJournal(
                    $locked,
                    $entryDate,
                    $memo . ' (TAX extension)',
                    $this->mirrorLines($lines),
                    'TAX-JV-',
                    AccountingBook::CODE_TAX,
                );
                $this->recordPivot($locked, null, $taxJournal, AccountingBook::CODE_TAX, LeaseScheduleJournal::STAGE_COMMENCEMENT);
            }

            return $locked->refresh();
        });
    }

    private function postJournal(
        LeaseContract $contract,
        string $entryDate,
        string $description,
        array $lines,
        string $entryNumberPrefix = 'JV-',
        ?string $bookCode = null,
    ): JournalEntry {
        $journal = $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $contract->contract_number,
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

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function mirrorLines(array $lines): array
    {
        return array_map(fn (array $line): array => [
            'account_id' => $line['account_id'],
            'branch_id' => $line['branch_id'],
            'debit' => $line['credit'],
            'credit' => $line['debit'],
            'memo' => $line['memo'],
        ], $lines);
    }
}

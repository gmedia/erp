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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Remeasurement sewa PSAK 73 / IFRS 16 (T9A-PR7, #1682).
 *
 * Mengganti periode tersisa dengan jadwal baru berversi dan memposting selisih
 * liabilitas terhadap ROU sesuai par. 46(a): bila penurunan liabilitas melebihi
 * nilai buku ROU, ROU dikurangi sampai 0,00 dan sisanya diakui sebagai laba P&L.
 * Buku `TAX` ekstensi menerima jurnal cermin agar gabungan STATUTORY + TAX
 * mempertahankan ROU dan liabilitas sewa 0,00.
 */
class RemeasureLeaseContractAction
{
    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly LeasePresentValueCalculator $calculator,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
    ) {}

    public function execute(LeaseContract $contract, array $data = [], mixed ...$options): LeaseContract
    {
        $positionalKeys = [
            'new_monthly_payment_amount',
            'new_annual_ibr_percent',
            'new_term_months',
            'remeasurement_date',
            'exchange_rate',
        ];

        foreach ($options as $key => $value) {
            if (is_int($key)) {
                if (isset($positionalKeys[$key])) {
                    $data[$positionalKeys[$key]] = $value;
                }

                continue;
            }

            $snakeKey = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $key));
            $data[$snakeKey] = $value;
        }

        return DB::transaction(function () use ($contract, $data): LeaseContract {
            /** @var LeaseContract $locked */
            $locked = LeaseContract::query()->lockForUpdate()->findOrFail($contract->id);

            if ($locked->status !== LeaseContract::STATUS_ACTIVE) {
                throw ApiErrorException::translated(422, 'lease.invalid_status_transition', 'lease.invalid_status_transition');
            }

            $newMonthlyPayment = (string) ($data['new_monthly_payment_amount'] ?? $locked->monthly_payment_amount);
            $newAnnualIbr = (string) ($data['new_annual_ibr_percent'] ?? $locked->annual_ibr_percent);
            $newTermMonths = (int) ($data['new_term_months'] ?? 0);
            $remeasurementDateRaw = $data['remeasurement_date'] ?? null;

            if ($newTermMonths < 1) {
                throw ValidationException::withMessages([
                    'new_term_months' => 'The new term months must be at least 1.',
                ]);
            }

            if ($remeasurementDateRaw === null || trim((string) $remeasurementDateRaw) === '') {
                throw ValidationException::withMessages([
                    'remeasurement_date' => 'The remeasurement date is required.',
                ]);
            }

            $remeasurementDate = Carbon::parse((string) $remeasurementDateRaw)->toDateString();
            $newExchangeRate = isset($data['exchange_rate']) && $data['exchange_rate'] !== null && trim((string) $data['exchange_rate']) !== ''
                ? (string) $data['exchange_rate']
                : (string) $locked->exchange_rate;

            $this->assertPeriodOpen($locked, $remeasurementDate);

            $carryingRate = bcadd((string) $locked->exchange_rate, '0', 6);
            $lastPosted = LeaseSchedule::query()
                ->where('lease_contract_id', $locked->id)
                ->where('status', LeaseSchedule::STATUS_POSTED)
                ->orderByDesc('due_date')
                ->orderByDesc('id')
                ->first();

            if ($lastPosted !== null) {
                $currentLiabilityFunctional = $this->round2(
                    bcmul((string) $lastPosted->closing_liability, $carryingRate, 8),
                );
                $currentRouFunctional = bcadd((string) $lastPosted->closing_rou_nbv_functional, '0', 2);
            } else {
                $currentLiabilityFunctional = bcadd((string) $locked->initial_liability_functional, '0', 2);
                $currentRouFunctional = bcadd((string) $locked->initial_rou_functional, '0', 2);
            }

            LeaseSchedule::query()
                ->where('lease_contract_id', $locked->id)
                ->where('status', LeaseSchedule::STATUS_SCHEDULED)
                ->update(['status' => LeaseSchedule::STATUS_SUPERSEDED]);

            $newVersion = (int) $locked->version + 1;
            $locked->update([
                'monthly_payment_amount' => $newMonthlyPayment,
                'annual_ibr_percent' => $newAnnualIbr,
                'exchange_rate' => $newExchangeRate,
                'version' => $newVersion,
            ]);

            $result = $this->calculator->calculate([
                'term_months' => $newTermMonths,
                'payment_timing' => $locked->payment_timing,
                'monthly_payment_amount' => $newMonthlyPayment,
                'annual_ibr_percent' => $newAnnualIbr,
                'initial_direct_cost' => '0.00',
                'restoration_provision' => '0.00',
                'residual_guarantee' => '0.00',
                'exchange_rate' => $newExchangeRate,
                'commencement_date' => $remeasurementDate,
                'is_short_term_exempt' => (bool) $locked->is_short_term_exempt,
                'is_low_value_exempt' => (bool) $locked->is_low_value_exempt,
            ]);

            foreach ($result['schedule'] as $row) {
                LeaseSchedule::query()->create([
                    'lease_contract_id' => $locked->id,
                    'company_id' => $locked->company_id,
                    'contract_version' => $newVersion,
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

            $newLiabilityFunctional = bcadd((string) $result['initial_liability_functional'], '0', 2);
            $deltaLiabilityFunctional = bcsub($newLiabilityFunctional, $currentLiabilityFunctional, 2);

            $memo = 'Lease remeasurement ' . $locked->contract_number . ' v' . $newVersion;
            $branchId = (int) $locked->branch_id;
            $lines = [];

            if (bccomp($deltaLiabilityFunctional, '0', 2) >= 0) {
                if (bccomp($deltaLiabilityFunctional, '0', 2) > 0) {
                    $this->addLine($lines, $locked->rou_account_id, $deltaLiabilityFunctional, $memo, $branchId);
                    $this->addLine($lines, $locked->liability_account_id, bcsub('0', $deltaLiabilityFunctional, 2), $memo, $branchId);
                }
            } else {
                $absDelta = bcsub('0', $deltaLiabilityFunctional, 2);
                $rouReduction = bccomp($currentRouFunctional, $absDelta, 2) <= 0
                    ? $currentRouFunctional
                    : $absDelta;

                if (bccomp($rouReduction, '0', 2) < 0) {
                    $rouReduction = '0.00';
                }

                $gainAmount = bcsub($absDelta, $rouReduction, 2);

                $this->addLine($lines, $locked->liability_account_id, $absDelta, $memo, $branchId);
                $this->addLine($lines, $locked->rou_account_id, bcsub('0', $rouReduction, 2), $memo, $branchId);

                if (bccomp($gainAmount, '0', 2) > 0) {
                    $gainAccountId = $locked->depreciation_expense_account_id ?? $locked->interest_expense_account_id;
                    $this->addLine($lines, $gainAccountId, bcsub('0', $gainAmount, 2), $memo, $branchId);
                }
            }

            if ($lines !== []) {
                $statutoryJournal = $this->postJournal($locked, $remeasurementDate, $memo, $lines);
                $this->recordPivot($locked, $statutoryJournal, AccountingBook::CODE_STATUTORY);

                if ($this->shouldPostTaxMirror($locked)) {
                    $taxJournal = $this->postJournal(
                        $locked,
                        $remeasurementDate,
                        $memo . ' (TAX extension)',
                        $this->mirrorLines($lines),
                        'TAX-JV-',
                        AccountingBook::CODE_TAX,
                    );
                    $this->recordPivot($locked, $taxJournal, AccountingBook::CODE_TAX);
                }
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
            'reference' => $contract->contract_number . '-REM' . $contract->version,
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

    private function recordPivot(LeaseContract $contract, JournalEntry $journal, string $bookCode): void
    {
        LeaseScheduleJournal::query()->create([
            'lease_schedule_id' => null,
            'lease_contract_id' => $contract->id,
            'company_id' => $contract->company_id,
            'journal_entry_id' => $journal->id,
            'book_code' => $bookCode,
            'posting_stage' => LeaseScheduleJournal::STAGE_REMEASUREMENT,
        ]);
    }

    private function shouldPostTaxMirror(LeaseContract $contract): bool
    {
        if ($contract->tax_book_treatment !== LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE) {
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

    private function round2(string $value): string
    {
        return BcMath::round($value, 2);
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

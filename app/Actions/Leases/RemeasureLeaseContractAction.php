<?php

namespace App\Actions\Leases;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\Leases\Concerns\HandlesLeasePosting;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\AccountingBook;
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
    use HandlesLeasePosting;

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
            $newExchangeRate = isset($data['exchange_rate']) && trim((string) $data['exchange_rate']) !== ''
                ? (string) $data['exchange_rate']
                : (string) $locked->exchange_rate;

            $this->assertLeasePeriodOpen($this->periodGuard, $locked, $remeasurementDate);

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

            $this->storeLeaseSchedules($locked, $newVersion, $result['schedule']);

            $newLiabilityFunctional = bcadd((string) $result['initial_liability_functional'], '0', 2);
            $deltaLiabilityFunctional = bcsub($newLiabilityFunctional, $currentLiabilityFunctional, 2);

            $memo = 'Lease remeasurement ' . $locked->contract_number . ' v' . $newVersion;
            $branchId = (int) $locked->branch_id;
            $lines = [];

            if (bccomp($deltaLiabilityFunctional, '0', 2) >= 0) {
                if (bccomp($deltaLiabilityFunctional, '0', 2) > 0) {
                    $this->addLeaseLine($lines, $locked->rou_account_id, $deltaLiabilityFunctional, $memo, $branchId);
                    $this->addLeaseLine($lines, $locked->liability_account_id, bcsub('0', $deltaLiabilityFunctional, 2), $memo, $branchId);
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

                $this->addLeaseLine($lines, $locked->liability_account_id, $absDelta, $memo, $branchId);
                $this->addLeaseLine($lines, $locked->rou_account_id, bcsub('0', $rouReduction, 2), $memo, $branchId);

                if (bccomp($gainAmount, '0', 2) > 0) {
                    $gainAccountId = $locked->depreciation_expense_account_id ?? $locked->interest_expense_account_id;
                    $this->addLeaseLine($lines, $gainAccountId, bcsub('0', $gainAmount, 2), $memo, $branchId);
                }
            }

            if ($lines !== []) {
                $reference = $locked->contract_number . '-REM' . $locked->version;
                $statutoryJournal = $this->postLeaseJournal(
                    $this->createJournalEntry,
                    $locked,
                    $reference,
                    $remeasurementDate,
                    $memo,
                    $lines,
                );
                $this->recordLeasePivot($locked, null, $statutoryJournal, AccountingBook::CODE_STATUTORY, LeaseScheduleJournal::STAGE_REMEASUREMENT);

                if ($this->shouldPostTaxExtension($locked, false)) {
                    $taxJournal = $this->postLeaseJournal(
                        $this->createJournalEntry,
                        $locked,
                        $reference,
                        $remeasurementDate,
                        $memo . ' (TAX extension)',
                        $this->mirrorLeaseLines($lines),
                        'TAX-JV-',
                        AccountingBook::CODE_TAX,
                    );
                    $this->recordLeasePivot($locked, null, $taxJournal, AccountingBook::CODE_TAX, LeaseScheduleJournal::STAGE_REMEASUREMENT);
                }
            }

            return $locked->refresh();
        });
    }

    private function round2(string $value): string
    {
        return BcMath::round($value, 2);
    }
}

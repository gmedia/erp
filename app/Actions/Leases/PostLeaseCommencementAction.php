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
use Illuminate\Support\Facades\DB;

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
    use HandlesLeasePosting;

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
            $this->assertLeasePeriodOpen($this->periodGuard, $locked, $entryDate);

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

            $this->storeLeaseSchedules($locked, (int) $locked->version, $result['schedule']);

            $rate = (string) $locked->exchange_rate;
            $liabilityFunctional = (string) $result['initial_liability_functional'];
            $idcFunctional = $this->toLeaseFunctional((string) $locked->initial_direct_cost, $rate);
            $restorationFunctional = $this->toLeaseFunctional((string) $locked->restoration_provision, $rate);
            // ROU debit disamakan dengan total kredit agar selisih pembulatan FX 0,01 tidak membuat jurnal timpang.
            $rouFunctional = bcadd(bcadd($liabilityFunctional, $idcFunctional, 2), $restorationFunctional, 2);

            $memo = 'Lease commencement ' . $locked->contract_number;
            $lines = [];
            $this->addLeaseLine($lines, $locked->rou_account_id, $rouFunctional, $memo, (int) $locked->branch_id);
            $this->addLeaseLine($lines, $locked->liability_account_id, bcsub('0', $liabilityFunctional, 2), $memo, (int) $locked->branch_id);

            if (bccomp((string) $locked->initial_direct_cost, '0', 2) > 0) {
                $this->addLeaseLine($lines, $locked->rent_clearing_account_id, bcsub('0', $idcFunctional, 2), $memo, (int) $locked->branch_id);
            }

            if (bccomp((string) $locked->restoration_provision, '0', 2) > 0) {
                $restorationAccountId = $locked->restoration_provision_account_id ?? $locked->rent_clearing_account_id;
                $this->addLeaseLine($lines, $restorationAccountId, bcsub('0', $restorationFunctional, 2), $memo, (int) $locked->branch_id);
            }

            $statutoryJournal = $this->postLeaseJournal(
                $this->createJournalEntry,
                $locked,
                $locked->contract_number,
                $entryDate,
                $memo,
                $lines,
            );
            $this->recordLeasePivot($locked, null, $statutoryJournal, AccountingBook::CODE_STATUTORY, LeaseScheduleJournal::STAGE_COMMENCEMENT);

            if ($this->shouldPostTaxExtension($locked, true)) {
                $taxJournal = $this->postLeaseJournal(
                    $this->createJournalEntry,
                    $locked,
                    $locked->contract_number,
                    $entryDate,
                    $memo . ' (TAX extension)',
                    $this->mirrorLeaseLines($lines),
                    'TAX-JV-',
                    AccountingBook::CODE_TAX,
                );
                $this->recordLeasePivot($locked, null, $taxJournal, AccountingBook::CODE_TAX, LeaseScheduleJournal::STAGE_COMMENCEMENT);
            }

            return $locked->refresh();
        });
    }
}

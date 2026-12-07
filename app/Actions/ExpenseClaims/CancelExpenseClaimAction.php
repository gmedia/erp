<?php

namespace App\Actions\ExpenseClaims;

use App\Actions\Approvals\CancelApprovalRequestsForEntityAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\CashAdvance;
use App\Models\ExpenseClaim;
use App\Models\FiscalYear;
use App\Support\Database\TransactionRetrier;
use App\Support\Treasury\TreasuryJournalReverser;
use Illuminate\Support\Carbon;

/**
 * Batalkan klaim beban (T3B-PR2, #1049).
 *
 * - draft / pending_approval / approved / rejected: cukup ubah status ke `cancelled` (tanpa jurnal).
 * - posted / paid: jurnal posting dan (bila ada) jurnal pembayaran dibalik. Bila klaim menyelesaikan
 *   uang muka, `settled_amount` dan status uang muka dikembalikan atomik di bawah lockForUpdate.
 *
 * Klaim yang sudah `paid` dengan jurnal pembayaran dibalik: pembalikan memakai TreasuryJournalReverser.
 */
class CancelExpenseClaimAction
{
    private const SCALE = 2;

    public function __construct(
        private readonly TreasuryJournalReverser $reverser,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly CancelApprovalRequestsForEntityAction $cancelApprovals,
    ) {}

    public function execute(ExpenseClaim $claim): ExpenseClaim
    {
        return TransactionRetrier::run(function () use ($claim): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->lockForUpdate()->findOrFail($claim->id);

            if (in_array($locked->status, [ExpenseClaim::STATUS_CANCELLED], true)) {
                throw ApiErrorException::translated(422, 'treasury.not_cancellable', 'treasury.not_cancellable');
            }

            $this->cancelApprovals->execute(ExpenseClaim::class, (int) $locked->id);

            $isPosted = in_array($locked->status, [ExpenseClaim::STATUS_POSTED, ExpenseClaim::STATUS_PAID], true);

            if (! $isPosted) {
                $locked->update(['status' => ExpenseClaim::STATUS_CANCELLED]);

                return $locked->refresh()->load(ExpenseClaim::RESOURCE_RELATIONS);
            }

            $cancelDate = Carbon::now()->toDateString();
            $this->assertPeriodOpen($cancelDate);

            $reversalPosting = $this->reverser->reverse(
                originalJournalEntryId: $locked->journal_entry_id,
                reference: $locked->claim_number,
                label: 'Klaim Beban',
                entryDate: $cancelDate,
                branchId: (int) $locked->branch_id,
                sourceType: ExpenseClaim::class,
                sourceId: (int) $locked->id,
            );

            $reversalPayment = $this->reverser->reverse(
                originalJournalEntryId: $locked->payment_journal_entry_id,
                reference: $locked->claim_number,
                label: 'Pembayaran Klaim Beban',
                entryDate: $cancelDate,
                branchId: (int) $locked->branch_id,
                sourceType: ExpenseClaim::class,
                sourceId: (int) $locked->id,
            );

            $this->rollBackAdvance($locked);

            // Referensi pembalik utama: pembalik pembayaran bila ada, selain itu pembalik posting.
            $primaryReversal = $reversalPayment ?? $reversalPosting;

            $locked->update([
                'status' => ExpenseClaim::STATUS_CANCELLED,
                'reversal_journal_entry_id' => $primaryReversal?->id,
            ]);

            return $locked->refresh()->load(ExpenseClaim::RESOURCE_RELATIONS);
        });
    }

    /**
     * Kembalikan porsi penyelesaian klaim ke uang muka (settled_amount) dan hitung ulang statusnya.
     * Porsi = total - excess_reimburse (yang sebelumnya diselesaikan oleh uang muka).
     */
    private function rollBackAdvance(ExpenseClaim $claim): void
    {
        if ($claim->cash_advance_id === null) {
            return;
        }

        /** @var CashAdvance $advance */
        $advance = CashAdvance::query()->lockForUpdate()->findOrFail($claim->cash_advance_id);

        $settledPortion = bcsub((string) $claim->total_amount, (string) $claim->excess_reimburse_amount, self::SCALE);
        $settled = bcsub((string) $advance->settled_amount, $settledPortion, self::SCALE);

        if (bccomp($settled, '0.00', self::SCALE) < 0) {
            $settled = '0.00';
        }

        $fullyUsed = bccomp(bcadd($settled, (string) $advance->returned_amount, self::SCALE), (string) $advance->amount, self::SCALE) >= 0;
        $none = bccomp($settled, '0.00', self::SCALE) === 0 && bccomp((string) $advance->returned_amount, '0.00', self::SCALE) === 0;

        $advance->update([
            'settled_amount' => $settled,
            'status' => $none ? CashAdvance::STATUS_DISBURSED : ($fullyUsed ? CashAdvance::STATUS_SETTLED : CashAdvance::STATUS_PARTIALLY_SETTLED),
            'settled_at' => $fullyUsed ? $advance->settled_at : null,
        ]);
    }

    private function assertPeriodOpen(string $entryDate): void
    {
        $fiscalYearId = FiscalYear::query()
            ->where('start_date', '<=', $entryDate)
            ->where('end_date', '>=', $entryDate)
            ->value('id');

        if ($fiscalYearId !== null) {
            $this->periodGuard->execute((int) $fiscalYearId, $entryDate);
        }
    }
}

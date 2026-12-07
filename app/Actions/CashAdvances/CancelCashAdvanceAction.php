<?php

namespace App\Actions\CashAdvances;

use App\Actions\Approvals\CancelApprovalRequestsForEntityAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\CashAdvance;
use App\Models\FiscalYear;
use App\Support\Database\TransactionRetrier;
use App\Support\Treasury\TreasuryJournalReverser;
use Illuminate\Support\Carbon;

/**
 * Batalkan uang muka (T3B-PR2, #1049).
 *
 * - Sebelum dicairkan (draft / pending_approval / approved): status jadi `cancelled`; approval request
 *   yang masih pending/in_progress dibatalkan dan langkah pending di-skip (tidak ada jurnal).
 * - Sudah dicairkan: hanya boleh bila belum ada penyelesaian atau pengembalian (settled_amount dan
 *   returned_amount = 0). Jurnal pencairan dibalik lewat TreasuryJournalReverser; saldo tidak
 *   berubah karena tidak ada akumulasi yang perlu dikembalikan.
 *
 * Uang muka yang sudah punya settlement/return ditolak 422: pembatalannya harus lewat pengembalian sisa.
 */
class CancelCashAdvanceAction
{
    private const SCALE = 2;

    public function __construct(
        private readonly TreasuryJournalReverser $reverser,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly CancelApprovalRequestsForEntityAction $cancelApprovals,
    ) {}

    public function execute(CashAdvance $advance): CashAdvance
    {
        return TransactionRetrier::run(function () use ($advance): CashAdvance {
            /** @var CashAdvance $locked */
            $locked = CashAdvance::query()->lockForUpdate()->findOrFail($advance->id);

            if (in_array($locked->status, [CashAdvance::STATUS_SETTLED, CashAdvance::STATUS_CANCELLED], true)) {
                throw ApiErrorException::translated(422, 'treasury.not_cancellable', 'treasury.not_cancellable');
            }

            $hasUsage = bccomp((string) $locked->settled_amount, '0.00', self::SCALE) !== 0
                || bccomp((string) $locked->returned_amount, '0.00', self::SCALE) !== 0;

            if ($hasUsage || $locked->status === CashAdvance::STATUS_PARTIALLY_SETTLED) {
                throw ApiErrorException::translated(422, 'treasury.cash_advance_has_usage', 'treasury.cash_advance_has_usage');
            }

            $this->cancelApprovals->execute(CashAdvance::class, (int) $locked->id);

            $reversal = null;

            if ($locked->status === CashAdvance::STATUS_DISBURSED) {
                $cancelDate = Carbon::now()->toDateString();
                $this->assertPeriodOpen($cancelDate);

                $reversal = $this->reverser->reverse(
                    originalJournalEntryId: $locked->disbursement_journal_entry_id,
                    reference: $locked->advance_number,
                    label: 'Uang Muka',
                    entryDate: $cancelDate,
                    branchId: (int) $locked->branch_id,
                    sourceType: CashAdvance::class,
                    sourceId: (int) $locked->id,
                );
            }

            $locked->update([
                'status' => CashAdvance::STATUS_CANCELLED,
                'reversal_journal_entry_id' => $reversal?->id,
            ]);

            return $locked->refresh()->load(CashAdvance::RESOURCE_RELATIONS);
        });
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

<?php

namespace App\Actions\CashAdvances;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\CashAdvance;
use App\Models\FiscalYear;
use App\Support\Accounting\PostableAccountRule;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Cairkan uang muka (T3B-PR2, #1049) pada kurs pencairan R1 (exchange_rate dokumen):
 *
 *   Dr 11350 (treasury_employee_advance_account_id)  base_amount @ R1
 *   Cr payment_account_id (kas/bank)                 base_amount @ R1
 *
 * Kurs R1 dibekukan di dokumen; penyelesaian kelak memakai kurs historis ini (PSAK 10).
 * Akun pembayaran divalidasi PostableAccountRule (bail di depan agar input array tidak 500).
 */
class DisburseCashAdvanceAction
{
    public const DOCUMENT_TYPE = 'cash_advance';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly ResolveControlAccountAction $controlAccounts,
    ) {}

    public function execute(CashAdvance $advance, int $paymentAccountId): CashAdvance
    {
        return TransactionRetrier::run(function () use ($advance, $paymentAccountId): CashAdvance {
            /** @var CashAdvance $locked */
            $locked = CashAdvance::query()->lockForUpdate()->findOrFail($advance->id);

            if ($locked->status !== CashAdvance::STATUS_APPROVED) {
                throw ApiErrorException::translated(422, 'treasury.cash_advance_not_approved', 'treasury.cash_advance_not_approved');
            }

            $advanceAccount = $this->controlAccounts->resolveFxAccount(
                'treasury_employee_advance_account_id',
                $locked->request_date->toDateString(),
            );

            if ($paymentAccountId === (int) $advanceAccount->id) {
                throw ApiErrorException::translated(422, 'treasury.counterpart_equals_fund_account', 'treasury.counterpart_equals_fund_account');
            }

            $entryDate = Carbon::now()->toDateString();
            $this->assertPeriodOpen($entryDate);

            $base = (string) $locked->base_amount;

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $locked->advance_number,
                'description' => 'Pencairan uang muka ' . $locked->advance_number,
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => CashAdvance::class,
                'source_id' => $locked->id,
                'branch_id' => (int) $locked->branch_id,
                'lines' => [
                    [
                        'account_id' => (int) $advanceAccount->id,
                        'branch_id' => (int) $locked->branch_id,
                        'department_id' => null,
                        'debit' => $base,
                        'credit' => '0.00',
                        'memo' => $locked->advance_number,
                    ],
                    [
                        'account_id' => $paymentAccountId,
                        'branch_id' => (int) $locked->branch_id,
                        'department_id' => null,
                        'debit' => '0.00',
                        'credit' => $base,
                        'memo' => $locked->advance_number,
                    ],
                ],
            ]);

            $locked->update([
                'status' => CashAdvance::STATUS_DISBURSED,
                'payment_account_id' => $paymentAccountId,
                'disbursement_journal_entry_id' => $journal->id,
                'approved_by' => $locked->approved_by ?? Auth::id(),
                'disbursed_at' => now(),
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

<?php

namespace App\Actions\ExpenseClaims;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\ExpenseClaim;
use App\Models\FiscalYear;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Database\TransactionRetrier;
use App\Support\Treasury\TreasuryFxPlug;
use Illuminate\Support\Facades\Auth;

/**
 * Bayar klaim beban yang sudah diposting (T3B-PR2, #1049, PSAK 10): posted -> paid.
 *
 *   Dr 21250 (utang karyawan) @ kurs historis pengakuan utang
 *   Cr kas/bank               @ R2 (kurs pembayaran)
 *   selisih kurs              -> 71100 (laba) / 81100 (rugi) lewat TreasuryFxPlug
 *
 * Utang diakui pada R1 (standalone: base_total) atau pada R2 untuk kelebihan reimburse
 * (excess_reimburse_amount). Jumlah utang dibaca dari dokumen, tidak dihitung ulang dari kurs baru.
 */
class PayExpenseClaimAction
{
    private const SCALE = 2;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly ResolveControlAccountAction $controlAccounts,
        private readonly DocumentFxCalculator $fx,
    ) {}

    /**
     * @param  int  $bankAccountId  Akun kas/bank yang membayar (sudah divalidasi PostableAccountRule oleh FormRequest).
     * @param  string  $paymentRate  Kurs R2 pembayaran.
     */
    public function execute(ExpenseClaim $claim, int $bankAccountId, string $paymentRate, string $entryDate): ExpenseClaim
    {
        return TransactionRetrier::run(function () use ($claim, $bankAccountId, $paymentRate, $entryDate): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->lockForUpdate()->findOrFail($claim->id);

            if ($locked->status !== ExpenseClaim::STATUS_POSTED) {
                throw ApiErrorException::translated(422, 'treasury.claim_not_posted', 'treasury.claim_not_posted');
            }

            $this->assertPeriodOpen($entryDate);

            $branchId = (int) $locked->branch_id;
            $payable = $this->payableBase($locked);
            $r2 = DocumentFxCalculator::validatedRateOrFail($paymentRate, (string) $locked->currency, $entryDate);
            $cash = $this->fx->toBaseAmount($this->payableForeign($locked), $r2);

            $payableAccount = $this->controlAccounts->resolveFxAccount('treasury_expense_payable_account_id', $entryDate);

            $lines = [
                [
                    'account_id' => (int) $payableAccount->id,
                    'branch_id' => $branchId,
                    'department_id' => null,
                    'debit' => $payable,
                    'credit' => '0.00',
                    'memo' => $locked->claim_number,
                ],
                [
                    'account_id' => $bankAccountId,
                    'branch_id' => $branchId,
                    'department_id' => null,
                    'debit' => '0.00',
                    'credit' => $cash,
                    'memo' => $locked->claim_number,
                ],
            ];

            $plug = TreasuryFxPlug::balance($lines, $this->controlAccounts, $entryDate, $branchId, $locked->claim_number);

            if ($plug !== null) {
                $lines[] = $plug;
            }

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $locked->claim_number,
                'description' => 'Pembayaran klaim beban ' . $locked->claim_number,
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => ExpenseClaim::class,
                'source_id' => $locked->id,
                'branch_id' => $branchId,
                'lines' => $lines,
            ]);

            $locked->update([
                'status' => ExpenseClaim::STATUS_PAID,
                'payment_journal_entry_id' => $journal->id,
                'paid_at' => now(),
                'approved_by' => $locked->approved_by ?? Auth::id(),
            ]);

            return $locked->refresh()->load(ExpenseClaim::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * Utang yang diakui saat posting (BCMath): standalone = base_total; reimburse = base(excess, R2).
     */
    private function payableBase(ExpenseClaim $claim): string
    {
        if (bccomp((string) $claim->excess_reimburse_amount, '0.00', self::SCALE) > 0) {
            return $this->fx->toBaseAmount((string) $claim->excess_reimburse_amount, (string) $claim->exchange_rate);
        }

        return (string) $claim->base_total_amount;
    }

    /**
     * Nilai asing yang dibayar: excess_reimburse bila ada, selain itu total klaim.
     */
    private function payableForeign(ExpenseClaim $claim): string
    {
        return bccomp((string) $claim->excess_reimburse_amount, '0.00', self::SCALE) > 0
            ? (string) $claim->excess_reimburse_amount
            : (string) $claim->total_amount;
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

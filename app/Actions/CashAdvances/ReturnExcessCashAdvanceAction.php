<?php

namespace App\Actions\CashAdvances;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\CashAdvance;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Database\TransactionRetrier;
use App\Support\Treasury\TreasuryFxPlug;
use App\Support\Treasury\TreasuryPeriodGuard;

/**
 * Pengembalian sisa uang muka tanpa klaim (T3B-PR2, #1049, PSAK 10).
 *
 * Karyawan menyetor sisa kas muka ke kas/bank pada kurs pengembalian R2:
 *
 *   Dr payment_account (kas/bank)  returned @ R2
 *   Cr 11350                       returned @ R1 (kurs historis pencairan)
 *   selisih R2 vs R1               -> fx_realized_gain (71100) atau fx_realized_loss (81100)
 *
 * Jumlah dibatasi sisa = amount - settled - returned (BCMath). Bila lunas, status `settled`.
 */
class ReturnExcessCashAdvanceAction
{
    private const SCALE = 2;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly ResolveControlAccountAction $controlAccounts,
        private readonly DocumentFxCalculator $fx,
    ) {}

    /**
     * @param  string  $returnRate  Kurs R2 (kurs pada saat uang kembali diterima).
     */
    public function execute(CashAdvance $advance, string $amount, string $returnRate, string $entryDate): CashAdvance
    {
        return TransactionRetrier::run(function () use ($advance, $amount, $returnRate, $entryDate): CashAdvance {
            /** @var CashAdvance $locked */
            $locked = CashAdvance::query()->lockForUpdate()->findOrFail($advance->id);

            if (! in_array($locked->status, CashAdvance::SETTLABLE_STATUSES, true)) {
                throw ApiErrorException::translated(422, 'treasury.cash_advance_not_disbursed', 'treasury.cash_advance_not_disbursed');
            }

            if ($locked->payment_account_id === null) {
                throw ApiErrorException::translated(422, 'treasury.cash_advance_not_disbursed', 'treasury.cash_advance_not_disbursed');
            }

            $remaining = bcsub(
                bcsub((string) $locked->amount, (string) $locked->settled_amount, self::SCALE),
                (string) $locked->returned_amount,
                self::SCALE,
            );

            if (bccomp($amount, '0.00', self::SCALE) <= 0 || bccomp($amount, $remaining, self::SCALE) > 0) {
                throw ApiErrorException::translated(422, 'treasury.return_exceeds_remaining', 'treasury.return_exceeds_remaining');
            }

            $this->assertPeriodOpen($entryDate);

            $r1 = (string) $locked->exchange_rate;
            // Kurs R2 lewat resolver komersial: dokumen IDR dengan kurs != 1 ditolak 422 (B3).
            $r2 = $this->fx->resolveCommercialRate((string) $locked->currency, $entryDate, (int) $locked->branch_id, (int) $locked->company_id, $returnRate);

            $cashBase = $this->fx->toBaseAmount($amount, $r2);
            $advanceBase = $this->fx->toBaseAmount($amount, $r1);

            $advanceAccount = $this->controlAccounts->resolveFxAccount(
                'treasury_employee_advance_account_id',
                $entryDate,
            );

            $lines = [
                $this->line((int) $locked->payment_account_id, (int) $locked->branch_id, $locked->advance_number, $cashBase, debit: true),
                $this->line((int) $advanceAccount->id, (int) $locked->branch_id, $locked->advance_number, $advanceBase, debit: false),
            ];

            $plug = TreasuryFxPlug::balance($lines, $this->controlAccounts, $entryDate, (int) $locked->branch_id, $locked->advance_number);

            if ($plug !== null) {
                $lines[] = $plug;
            }

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $locked->advance_number,
                'description' => 'Pengembalian sisa uang muka ' . $locked->advance_number,
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => CashAdvance::class,
                'source_id' => $locked->id,
                'branch_id' => (int) $locked->branch_id,
                'lines' => $lines,
            ]);

            $returned = bcadd((string) $locked->returned_amount, $amount, self::SCALE);
            $settled = (string) $locked->settled_amount;
            $fullyUsed = bccomp(bcadd($settled, $returned, self::SCALE), (string) $locked->amount, self::SCALE) >= 0;

            $locked->update([
                'returned_amount' => $returned,
                'status' => $fullyUsed ? CashAdvance::STATUS_SETTLED : CashAdvance::STATUS_PARTIALLY_SETTLED,
                'settlement_journal_entry_id' => $journal->id,
                'settled_at' => $fullyUsed ? now() : $locked->settled_at,
            ]);

            return $locked->refresh()->load(CashAdvance::RESOURCE_RELATIONS);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function line(int $accountId, int $branchId, string $memo, string $amount, bool $debit): array
    {
        return [
            'account_id' => $accountId,
            'branch_id' => $branchId,
            'department_id' => null,
            'debit' => $debit ? $amount : '0.00',
            'credit' => $debit ? '0.00' : $amount,
            'memo' => $memo,
        ];
    }

    private function assertPeriodOpen(string $entryDate): void
    {
        TreasuryPeriodGuard::assertOpen($this->periodGuard, $entryDate);
    }
}

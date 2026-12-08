<?php

namespace App\Actions\ExpenseClaims;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\CashAdvance;
use App\Models\ExpenseClaim;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Accounting\DepartmentPostingRule;
use App\Support\Database\TransactionRetrier;
use App\Support\Treasury\TreasuryFxPlug;
use App\Support\Treasury\TreasuryPeriodGuard;
use Illuminate\Support\Facades\Auth;

/**
 * Posting klaim beban (T3B-PR2, #1049, PSAK 10). Membuat jurnal dan mengunci nilai historis.
 *
 * Standalone (tanpa uang muka), kurs R1 klaim:
 *   Dr akun beban tiap baris @R1 (DepartmentPostingRule)  /  Cr 21250 @R1 (utang karyawan)
 *
 * Penyelesaian uang muka, kurs R2 klaim, kas muka dicatat pada kurs historis pencairan R1:
 *   Dr akun beban tiap baris @R2
 *   Cr 11350 @R1 untuk porsi settlement = min(total, sisa)
 *   Cr 21250 @R2 untuk excess_reimburse (bila total > sisa)
 *   selisih kurs (Σdebit − Σkredit) -> 71100 (laba) / 81100 (rugi), dibuat via TreasuryFxPlug
 *
 * Sisa uang muka (sisa > total) menjadi excess_return_amount dan dikembalikan lewat return-excess.
 * Bila tidak ada kelebihan untuk direimburse, klaim langsung `paid`. Semua hitungan BCMath.
 */
class PostExpenseClaimAction
{
    private const SCALE = 2;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly ResolveControlAccountAction $controlAccounts,
        private readonly DocumentFxCalculator $fx,
    ) {}

    public function execute(ExpenseClaim $claim): ExpenseClaim
    {
        $this->assertNotSelfPosting($claim);

        return TransactionRetrier::run(function () use ($claim): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->lockForUpdate()->findOrFail($claim->id);

            if ($locked->status !== ExpenseClaim::STATUS_APPROVED) {
                throw ApiErrorException::translated(422, 'treasury.claim_not_approved', 'treasury.claim_not_approved');
            }

            $entryDate = $locked->claim_date->toDateString();
            $this->assertPeriodOpen($entryDate, $locked->company_id !== null ? (int) $locked->company_id : null, (int) $locked->branch_id);

            $advance = $locked->cash_advance_id !== null
                ? CashAdvance::query()->lockForUpdate()->findOrFail($locked->cash_advance_id)
                : null;

            $total = (string) $locked->total_amount;
            $rate = (string) $locked->exchange_rate;
            $branchId = (int) $locked->branch_id;

            $lines = $advance === null
                ? $this->standaloneLines($locked, $rate, $entryDate, $branchId)
                : $this->expenseLines($locked, $rate, $branchId);

            $settlement = null;

            if ($advance !== null) {
                $this->assertAdvanceSettlable($advance, $locked);
                $settlement = $this->settlementAmounts($advance, $total);
                $lines = [...$lines, ...$this->settlementCreditLines($settlement, $advance, $locked, $rate, $entryDate, $branchId)];
            }

            // Plug kurs hanya untuk penyelesaian uang muka; klaim standalone tidak pernah membukukan 71100/81100 (B9).
            if ($advance !== null) {
                $plug = TreasuryFxPlug::balance($lines, $this->controlAccounts, $entryDate, $branchId, $locked->claim_number);

                if ($plug !== null) {
                    $lines[] = $plug;
                }
            }

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $locked->claim_number,
                'description' => 'Posting klaim beban ' . $locked->claim_number,
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => ExpenseClaim::class,
                'source_id' => $locked->id,
                'branch_id' => $branchId,
                'company_id' => $locked->company_id,
                'lines' => $lines,
            ]);

            $excessReimburse = $settlement['reimburse'] ?? '0.00';
            $excessReturn = $settlement['return'] ?? '0.00';

            // Standalone selalu menunggu pembayaran (posted). Penyelesaian uang muka tanpa kelebihan langsung paid.
            $fullyPaid = $settlement !== null && bccomp($excessReimburse, '0.00', self::SCALE) === 0;

            $locked->update([
                'status' => $fullyPaid ? ExpenseClaim::STATUS_PAID : ExpenseClaim::STATUS_POSTED,
                'journal_entry_id' => $journal->id,
                'excess_return_amount' => $excessReturn,
                'excess_reimburse_amount' => $excessReimburse,
                'approved_by' => $locked->approved_by ?? Auth::id(),
                'posted_at' => now(),
                'paid_at' => $fullyPaid ? now() : null,
            ]);

            if ($advance !== null) {
                $advance->update([
                    'settled_amount' => $settlement['settledTotal'],
                    'status' => $settlement['fullyUsed'] ? CashAdvance::STATUS_SETTLED : CashAdvance::STATUS_PARTIALLY_SETTLED,
                    'settlement_journal_entry_id' => $journal->id,
                    'settled_at' => $settlement['fullyUsed'] ? now() : $advance->settled_at,
                ]);
            }

            return $locked->refresh()->load(ExpenseClaim::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * SoD (#1049): pembuat klaim atau karyawan pemohon tidak boleh memposting klaimnya sendiri.
     */
    private function assertNotSelfPosting(ExpenseClaim $claim): void
    {
        $userId = (int) Auth::id();

        if (in_array($userId, $claim->forbidsSelfApprovalUserIds(), true)) {
            throw ApiErrorException::translated(403, 'treasury.self_approval_forbidden', 'treasury.self_approval_forbidden');
        }
    }

    /**
     * Baris standalone: beban @R1 dan utang 21250 @R1 sebesar jumlah eksak base_amount tiap baris.
     * Kredit memakai jumlah baris (bukan total dibulatkan), sehingga jurnal seimbang tanpa plug kurs (B9).
     *
     * @return list<array<string, mixed>>
     */
    private function standaloneLines(ExpenseClaim $claim, string $rate, string $entryDate, int $branchId): array
    {
        $lines = $this->expenseLines($claim, $rate, $branchId);
        $payable = $this->controlAccounts->resolveFxAccount('treasury_expense_payable_account_id', $entryDate);

        $baseSum = '0.00';

        foreach ($lines as $line) {
            $baseSum = bcadd($baseSum, (string) $line['debit'], self::SCALE);
        }

        $lines[] = [
            'account_id' => $payable->id,
            'branch_id' => $branchId,
            'department_id' => null,
            'debit' => '0.00',
            'credit' => $baseSum,
            'memo' => $claim->claim_number,
        ];

        return $lines;
    }

    /**
     * Uang muka yang dikunci harus masih bisa diselesaikan (B2). Mencegah kebangkitan status `cancelled`
     * dan baris GL bernilai 0.00 pada 11350 bila sisanya sudah habis.
     */
    private function assertAdvanceSettlable(CashAdvance $advance, ExpenseClaim $claim): void
    {
        if (! in_array($advance->status, CashAdvance::SETTLABLE_STATUSES, true)) {
            throw ApiErrorException::translated(422, 'treasury.cash_advance_not_settlable', 'treasury.cash_advance_not_settlable');
        }

        $remaining = bcsub(
            bcsub((string) $advance->amount, (string) $advance->settled_amount, self::SCALE),
            (string) $advance->returned_amount,
            self::SCALE,
        );

        if (bccomp($remaining, '0.00', self::SCALE) <= 0) {
            throw ApiErrorException::translated(422, 'treasury.cash_advance_not_settlable', 'treasury.cash_advance_not_settlable');
        }

        if ((string) $advance->currency !== (string) $claim->currency) {
            throw ApiErrorException::translated(422, 'treasury.currency_mismatch', 'treasury.currency_mismatch');
        }

        if ((int) $advance->branch_id !== (int) $claim->branch_id) {
            throw ApiErrorException::translated(422, 'treasury.cash_advance_branch_mismatch', 'treasury.cash_advance_branch_mismatch');
        }

        if ((int) $advance->employee_id !== (int) $claim->employee_id) {
            throw ApiErrorException::translated(422, 'treasury.cash_advance_employee_mismatch', 'treasury.cash_advance_employee_mismatch');
        }
    }

    /**
     * Baris beban per kategori: DepartmentPostingRule menentukan apakah departemen melekat.
     *
     * @return list<array<string, mixed>>
     */
    private function expenseLines(ExpenseClaim $claim, string $rate, int $branchId): array
    {
        $claim->loadMissing('lines.expenseCategory');
        $lines = [];

        foreach ($claim->lines as $line) {
            $accountId = (int) $line->expenseCategory->default_account_id;
            $accountType = DepartmentPostingRule::accountTypesById([$accountId])[$accountId] ?? null;

            $lines[] = [
                'account_id' => $accountId,
                'branch_id' => $branchId,
                'department_id' => DepartmentPostingRule::resolve(
                    $line->department_id !== null ? (int) $line->department_id : null,
                    $accountType,
                ),
                'project_id' => $line->project_id,
                'project_task_id' => $line->project_id !== null ? $line->project_task_id : null,
                'debit' => $this->fx->toBaseAmount((string) $line->amount, $rate),
                'credit' => '0.00',
                'memo' => $line->description,
            ];
        }

        return $lines;
    }

    /**
     * Hitung porsi penyelesaian (BCMath) dari sisa uang muka.
     *
     * @return array{settle: string, return: string, reimburse: string, settledTotal: string, fullyUsed: bool}
     */
    private function settlementAmounts(CashAdvance $advance, string $total): array
    {
        $remaining = bcsub(
            bcsub((string) $advance->amount, (string) $advance->settled_amount, self::SCALE),
            (string) $advance->returned_amount,
            self::SCALE,
        );

        $settle = bccomp($total, $remaining, self::SCALE) <= 0 ? $total : $remaining;
        $excessReimburse = bccomp($total, $remaining, self::SCALE) > 0 ? bcsub($total, $remaining, self::SCALE) : '0.00';
        $excessReturn = bccomp($remaining, $total, self::SCALE) > 0 ? bcsub($remaining, $total, self::SCALE) : '0.00';
        $settledTotal = bcadd((string) $advance->settled_amount, $settle, self::SCALE);
        $fullyUsed = bccomp(bcadd($settledTotal, (string) $advance->returned_amount, self::SCALE), (string) $advance->amount, self::SCALE) >= 0;

        return [
            'settle' => $settle,
            'return' => $excessReturn,
            'reimburse' => $excessReimburse,
            'settledTotal' => $settledTotal,
            'fullyUsed' => $fullyUsed,
        ];
    }

    /**
     * Kredit 11350 pada kurs historis R1 (porsi settlement) dan 21250 @R2 (kelebihan reimburse).
     *
     * @param  array{settle: string, return: string, reimburse: string, settledTotal: string, fullyUsed: bool}  $settlement
     * @return list<array<string, mixed>>
     */
    private function settlementCreditLines(array $settlement, CashAdvance $advance, ExpenseClaim $claim, string $rate, string $entryDate, int $branchId): array
    {
        $lines = [];

        $advanceAccount = $this->controlAccounts->resolveFxAccount('treasury_employee_advance_account_id', $entryDate);
        $lines[] = [
            'account_id' => $advanceAccount->id,
            'branch_id' => $branchId,
            'department_id' => null,
            'debit' => '0.00',
            // Kurs historis pencairan (R1) = exchange_rate dokumen uang muka.
            'credit' => $this->fx->toBaseAmount($settlement['settle'], (string) $advance->exchange_rate),
            'memo' => $claim->claim_number,
        ];

        if (bccomp($settlement['reimburse'], '0.00', self::SCALE) > 0) {
            $payable = $this->controlAccounts->resolveFxAccount('treasury_expense_payable_account_id', $entryDate);
            $lines[] = [
                'account_id' => $payable->id,
                'branch_id' => $branchId,
                'department_id' => null,
                'debit' => '0.00',
                'credit' => $this->fx->toBaseAmount($settlement['reimburse'], $rate),
                'memo' => $claim->claim_number,
            ];
        }

        return $lines;
    }

    private function assertPeriodOpen(string $entryDate, ?int $companyId, int $branchId): void
    {
        TreasuryPeriodGuard::assertOpen($this->periodGuard, $entryDate, $companyId, $branchId);
    }
}

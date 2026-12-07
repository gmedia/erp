<?php

namespace App\Actions\PettyCash;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Support\Accounting\DepartmentPostingRule;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\Auth;

/**
 * Posting transaksi kas kecil (T3B-PR1, #1036): membuat jurnal dan memperbarui saldo dana secara atomik.
 *
 *   disbursement : Dr akun beban kategori / Cr fund.gl_account_id     (saldo turun)
 *   opening      : Dr fund.gl_account_id / Cr counterpart_account_id  (saldo naik, tolak > imprest_limit)
 *   replenishment: Dr fund.gl_account_id / Cr counterpart_account_id  (saldo naik, tolak > imprest_limit)
 *   return       : Dr counterpart_account_id / Cr fund.gl_account_id  (saldo turun)
 *
 * Semua hitungan memakai BCMath. Kunci `PettyCashFund` diambil dulu agar dua posting
 * bersamaan tidak sama-sama lolos guard saldo. Pemanggil tidak perlu membungkus transaksi.
 */
class PostPettyCashTransactionAction
{
    public const DOCUMENT_TYPE = 'petty_cash_transaction';

    public const DOCUMENT_PREFIX = 'PCV';

    private const SCALE = 2;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly PromoteChunkedUploadAction $promoteUpload,
    ) {}

    /**
     * @param  string|null  $receiptUploadId  Token chunk upload kwitansi (wajib bila kategori mensyaratkan kwitansi).
     */
    public function execute(PettyCashTransaction $transaction, ?string $receiptUploadId = null): PettyCashTransaction
    {
        if ($transaction->status !== PettyCashTransaction::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'treasury.not_draft', 'treasury.not_draft');
        }

        $this->assertNotSelfPosting($transaction);

        return TransactionRetrier::run(function () use ($transaction, $receiptUploadId): PettyCashTransaction {
            /** @var PettyCashFund $fund */
            $fund = PettyCashFund::query()->lockForUpdate()->findOrFail($transaction->petty_cash_fund_id);

            // Dana dicek ulang di bawah kunci: dana yang dinonaktifkan sesudah draft dibuat tidak boleh diposting (B6).
            if (! $fund->is_active) {
                throw ApiErrorException::translated(422, 'treasury.fund_inactive', 'treasury.fund_inactive');
            }

            /** @var PettyCashTransaction $locked */
            $locked = PettyCashTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($locked->status !== PettyCashTransaction::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'treasury.not_draft', 'treasury.not_draft');
            }

            $category = $locked->expense_category_id !== null
                ? ExpenseCategory::query()->find($locked->expense_category_id)
                : null;

            $receiptPath = $this->resolveReceipt($locked, $category, $receiptUploadId);
            $newBalance = $this->balanceAfter($locked, $fund);

            $entryDate = $locked->transaction_date->format('Y-m-d');
            $this->assertPeriodOpen($entryDate);

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $locked->transaction_number,
                'description' => $locked->description,
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => PettyCashTransaction::class,
                'source_id' => $locked->id,
                'branch_id' => (int) $locked->branch_id,
                'lines' => $this->journalLines($locked, $fund, $category),
            ]);

            $fund->update(['current_balance' => $newBalance]);

            $locked->update([
                'status' => PettyCashTransaction::STATUS_POSTED,
                'journal_entry_id' => $journal->id,
                'receipt_path' => $receiptPath ?? $locked->receipt_path,
                'approved_by' => Auth::id(),
                'posted_at' => now(),
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Segregation of duties (#1036): pengguna yang membuat transaksi tidak boleh memposting sendiri.
     */
    private function assertNotSelfPosting(PettyCashTransaction $transaction): void
    {
        if ($transaction->created_by !== null && (int) $transaction->created_by === (int) Auth::id()) {
            throw ApiErrorException::translated(403, 'treasury.self_approval_forbidden', 'treasury.self_approval_forbidden');
        }
    }

    /**
     * Saldo setelah transaksi, dihitung BCMath. Melempar 422 bila melanggar batas dana.
     */
    private function balanceAfter(PettyCashTransaction $transaction, PettyCashFund $fund): string
    {
        $balance = (string) $fund->current_balance;
        $amount = (string) $transaction->amount;

        // Disbursement dan return sama-sama mengkredit fund.gl_account_id (arus keluar kas).
        if (in_array($transaction->type, [PettyCashTransaction::TYPE_DISBURSEMENT, PettyCashTransaction::TYPE_RETURN], true)) {
            if (bccomp($balance, $amount, self::SCALE) < 0) {
                throw ApiErrorException::translated(422, 'treasury.insufficient_balance', 'treasury.insufficient_balance');
            }

            return bcsub($balance, $amount, self::SCALE);
        }

        $newBalance = bcadd($balance, $amount, self::SCALE);

        if (bccomp($newBalance, (string) $fund->imprest_limit, self::SCALE) > 0) {
            throw ApiErrorException::translated(422, 'treasury.exceeds_imprest_limit', 'treasury.exceeds_imprest_limit');
        }

        return $newBalance;
    }

    /**
     * Kwitansi wajib bila kategori mensyaratkannya pada disbursement. Token dipromosikan di dalam transaksi bisnis.
     */
    private function resolveReceipt(PettyCashTransaction $transaction, ?ExpenseCategory $category, ?string $receiptUploadId): ?string
    {
        $needsReceipt = $transaction->type === PettyCashTransaction::TYPE_DISBURSEMENT
            && $category !== null
            && $category->requires_receipt;

        if ($receiptUploadId === null || $receiptUploadId === '') {
            if ($needsReceipt && $transaction->receipt_path === null) {
                throw ApiErrorException::translated(422, 'treasury.receipt_required', 'treasury.receipt_required');
            }

            return null;
        }

        return $this->promoteUpload->execute($receiptUploadId, 'petty_cash_voucher');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function journalLines(PettyCashTransaction $transaction, PettyCashFund $fund, ?ExpenseCategory $category): array
    {
        $amount = (string) $transaction->amount;
        $fundAccountId = (int) $fund->gl_account_id;
        $branchId = (int) $transaction->branch_id;
        $memo = $transaction->transaction_number;

        if ($transaction->type === PettyCashTransaction::TYPE_DISBURSEMENT) {
            if ($category === null || $category->default_account_id === null) {
                throw ApiErrorException::translated(422, 'treasury.expense_account_missing', 'treasury.expense_account_missing');
            }

            $expenseAccountId = (int) $category->default_account_id;

            if ($expenseAccountId === $fundAccountId) {
                throw ApiErrorException::translated(422, 'treasury.counterpart_equals_fund_account', 'treasury.counterpart_equals_fund_account');
            }

            return [
                $this->line($expenseAccountId, $branchId, $transaction, $amount, debit: true, memo: $memo),
                $this->line($fundAccountId, $branchId, $transaction, $amount, debit: false, memo: $memo),
            ];
        }

        $counterpartId = $transaction->counterpart_account_id;

        if ($counterpartId === null) {
            throw ApiErrorException::translated(422, 'treasury.counterpart_account_required', 'treasury.counterpart_account_required');
        }

        $counterpartId = (int) $counterpartId;

        if ($counterpartId === $fundAccountId) {
            throw ApiErrorException::translated(422, 'treasury.counterpart_equals_fund_account', 'treasury.counterpart_equals_fund_account');
        }

        if ($transaction->type === PettyCashTransaction::TYPE_RETURN) {
            return [
                $this->line($counterpartId, $branchId, $transaction, $amount, debit: true, memo: $memo),
                $this->line($fundAccountId, $branchId, $transaction, $amount, debit: false, memo: $memo),
            ];
        }

        return [
            $this->line($fundAccountId, $branchId, $transaction, $amount, debit: true, memo: $memo),
            $this->line($counterpartId, $branchId, $transaction, $amount, debit: false, memo: $memo),
        ];
    }

    /**
     * Satu baris jurnal. Departemen hanya melekat pada akun beban/pendapatan (DepartmentPostingRule).
     *
     * @return array<string, mixed>
     */
    private function line(int $accountId, int $branchId, PettyCashTransaction $transaction, string $amount, bool $debit, string $memo): array
    {
        $accountType = DepartmentPostingRule::accountTypesById([$accountId])[$accountId] ?? null;

        return [
            'account_id' => $accountId,
            'branch_id' => $branchId,
            'department_id' => DepartmentPostingRule::resolve(
                $transaction->department_id !== null ? (int) $transaction->department_id : null,
                $accountType,
            ),
            'debit' => $debit ? $amount : '0.00',
            'credit' => $debit ? '0.00' : $amount,
            'memo' => $memo,
        ];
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

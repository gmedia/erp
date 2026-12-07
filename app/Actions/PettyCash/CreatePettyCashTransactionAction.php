<?php

namespace App\Actions\PettyCash;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Buat transaksi kas kecil berstatus draft (T3B-PR1, #1036). Nomor `PCV-YYYY-000001` diterbitkan
 * lewat GenerateDefaultDocumentNumberAction. Cabang transaksi diturunkan dari dana (bukan input bebas).
 */
class CreatePettyCashTransactionAction
{
    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly PromoteChunkedUploadAction $promoteUpload,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(array $validated): PettyCashTransaction
    {
        return TransactionRetrier::run(function () use ($validated): PettyCashTransaction {
            /** @var PettyCashFund $fund */
            $fund = PettyCashFund::query()->whereKey((int) $validated['petty_cash_fund_id'])->firstOrFail();

            if (! $fund->is_active) {
                throw ApiErrorException::translated(422, 'treasury.fund_inactive', 'treasury.fund_inactive');
            }

            // Counterpart tidak boleh sama dengan akun GL dana: jurnal akan saling meniadakan (B6).
            $counterpartId = isset($validated['counterpart_account_id']) ? (int) $validated['counterpart_account_id'] : null;

            if ($counterpartId !== null && $counterpartId === (int) $fund->gl_account_id) {
                throw ApiErrorException::translated(422, 'treasury.counterpart_equals_fund_account', 'treasury.counterpart_equals_fund_account');
            }

            $date = Carbon::parse((string) $validated['transaction_date']);
            $branch = Branch::query()->whereKey($fund->branch_id)->firstOrFail();

            $transaction = PettyCashTransaction::query()->create([
                'transaction_number' => $this->numbers->execute(
                    documentType: PostPettyCashTransactionAction::DOCUMENT_TYPE,
                    prefix: PostPettyCashTransactionAction::DOCUMENT_PREFIX,
                    branchId: (int) $branch->id,
                    date: $date,
                    companyId: $branch->company_id,
                    existingModel: PettyCashTransaction::class,
                    numberColumn: 'transaction_number',
                ),
                'petty_cash_fund_id' => $fund->id,
                'branch_id' => $fund->branch_id,
                'company_id' => $fund->company_id,
                'type' => (string) $validated['type'],
                'transaction_date' => $date->toDateString(),
                'expense_category_id' => $validated['expense_category_id'] ?? null,
                'department_id' => $validated['department_id'] ?? null,
                'counterpart_account_id' => $validated['counterpart_account_id'] ?? null,
                'amount' => (string) $validated['amount'],
                'description' => (string) $validated['description'],
                'receipt_path' => $this->promoteReceipt($validated['receipt_upload_id'] ?? null),
                'status' => PettyCashTransaction::STATUS_DRAFT,
                'created_by' => Auth::id(),
            ]);

            return $transaction->load(['fund', 'expenseCategory', 'department', 'counterpartAccount']);
        }, 'concurrency.conflict');
    }

    /**
     * Bukti yang diunggah pembuat draft dipromosikan di dalam transaksi bisnis (B4, SoD-compatible).
     */
    private function promoteReceipt(?string $receiptUploadId): ?string
    {
        if ($receiptUploadId === null || $receiptUploadId === '') {
            return null;
        }

        return $this->promoteUpload->execute($receiptUploadId, 'petty_cash_voucher');
    }
}

<?php

namespace App\Actions\PettyCash;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Support\Database\TransactionRetrier;

/**
 * Ubah transaksi kas kecil berstatus draft (T3B-PR1, #1036).
 *
 * Dana dan cabang tidak dapat diganti. Bila `receipt_upload_id` dikirim, bukti dipromosikan
 * di dalam transaksi bisnis agar token tidak terbuang (B4).
 */
class UpdatePettyCashTransactionAction
{
    public function __construct(
        private readonly PromoteChunkedUploadAction $promoteUpload,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(PettyCashTransaction $transaction, array $validated): PettyCashTransaction
    {
        unset($validated['petty_cash_fund_id']);

        return TransactionRetrier::run(function () use ($transaction, $validated): PettyCashTransaction {
            $locked = PettyCashTransaction::query()->whereKey($transaction->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== PettyCashTransaction::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'treasury.not_draft', 'treasury.not_draft');
            }

            $fund = PettyCashFund::query()->whereKey($locked->petty_cash_fund_id)->firstOrFail();
            $counterpartId = isset($validated['counterpart_account_id']) ? (int) $validated['counterpart_account_id'] : null;

            if ($counterpartId !== null && $counterpartId === (int) $fund->gl_account_id) {
                throw ApiErrorException::translated(422, 'treasury.counterpart_equals_fund_account', 'treasury.counterpart_equals_fund_account');
            }

            $receiptUploadId = $validated['receipt_upload_id'] ?? null;
            unset($validated['receipt_upload_id']);

            if (is_string($receiptUploadId) && $receiptUploadId !== '') {
                $validated['receipt_path'] = $this->promoteUpload->execute($receiptUploadId, 'petty_cash_voucher');
            }

            $transaction->update($validated);

            return $transaction->refresh();
        }, 'concurrency.conflict');
    }
}

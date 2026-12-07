<?php

namespace App\Http\Requests\Treasury;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\PettyCashTransaction;
use App\Support\Uploads\UploadTokenRule;

/**
 * Validasi transaksi kas kecil berstatus draft (T3B-PR1, #1036).
 *
 * Kwitansi dikirim sebagai `receipt_upload_id` (token chunk upload, Rule 9), bukan berkas multipart.
 * Cabang tidak diterima dari payload: diturunkan dari dana.
 */
class SavePettyCashTransactionRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(): array
    {
        return [
            'petty_cash_fund_id' => 'required|integer|exists:petty_cash_funds,id',
            'type' => 'required|string|in:' . implode(',', [
                PettyCashTransaction::TYPE_OPENING,
                PettyCashTransaction::TYPE_DISBURSEMENT,
                PettyCashTransaction::TYPE_REPLENISHMENT,
                PettyCashTransaction::TYPE_RETURN,
            ]),
            'transaction_date' => 'required|date',
            'amount' => 'required|numeric|gt:0|max:9999999999999.99',
            'description' => 'required|string|max:2000',
            'expense_category_id' => 'nullable|integer|exists:expense_categories,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'counterpart_account_id' => 'nullable|integer|exists:accounts,id',
            'receipt_upload_id' => ['nullable', 'string', 'size:26', new UploadTokenRule('petty_cash_voucher')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor();
    }
}

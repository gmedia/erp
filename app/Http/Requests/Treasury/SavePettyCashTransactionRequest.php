<?php

namespace App\Http\Requests\Treasury;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\PettyCashTransaction;
use App\Support\Accounting\PostableAccountRule;
use App\Support\Uploads\UploadTokenRule;

/**
 * Validasi transaksi kas kecil berstatus draft (T3B-PR1, #1036).
 *
 * Kwitansi dikirim sebagai `receipt_upload_id` (token chunk upload, Rule 9), bukan berkas multipart.
 * Cabang tidak diterima dari payload: diturunkan dari dana. Dana tidak dapat diganti saat update.
 */
class SavePettyCashTransactionRequest extends AuthorizedFormRequest
{
    /**
     * Nominal uang: maksimal 13 digit bulat + 2 desimal (sesuai DECIMAL(15,2)); menolak notasi ilmiah.
     */
    private const MONEY_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate = true): array
    {
        $required = $isCreate ? 'required' : 'sometimes|required';

        return [
            'petty_cash_fund_id' => $isCreate ? 'required|integer|exists:petty_cash_funds,id' : 'prohibited',
            'type' => $required . '|string|in:' . implode(',', [
                PettyCashTransaction::TYPE_OPENING,
                PettyCashTransaction::TYPE_DISBURSEMENT,
                PettyCashTransaction::TYPE_REPLENISHMENT,
                PettyCashTransaction::TYPE_RETURN,
            ]),
            'transaction_date' => $required . '|date_format:Y-m-d',
            'amount' => [...($isCreate ? ['required'] : ['sometimes', 'required']), 'numeric', 'min:0.01', self::MONEY_REGEX, 'max:9999999999999.99'],
            'description' => $required . '|string|max:2000',
            'expense_category_id' => 'nullable|integer|exists:expense_categories,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'counterpart_account_id' => 'nullable|integer',
            'receipt_upload_id' => ['nullable', 'string', 'size:26', new UploadTokenRule('petty_cash_voucher')],
        ];
    }

    /**
     * Akun counterpart wajib postable (B6) lewat aturan bersama HasSometimesArrayRules.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = self::rulesFor($this->isMethod('POST'));
        $rules['counterpart_account_id'] = ['nullable', 'integer', PostableAccountRule::make()];

        return $rules;
    }
}

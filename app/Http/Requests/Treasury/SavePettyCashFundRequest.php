<?php

namespace App\Http\Requests\Treasury;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi bersama store & update dana kas kecil (T3B-PR1, #1036).
 *
 * `branch_id` dan `code` hanya diterima saat store. Saldo (`current_balance`) tidak pernah
 * bisa diubah lewat API: hanya posting dan pembatalan transaksi yang mengubahnya.
 */
class SavePettyCashFundRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes|required';

        return [
            'code' => $isCreate ? 'required|string|max:32|unique:petty_cash_funds,code' : 'missing',
            'name' => $required . '|string|max:120',
            'branch_id' => $isCreate ? 'required|integer|exists:branches,id' : 'prohibited',
            'gl_account_id' => $required . '|integer|exists:accounts,id',
            'custodian_employee_id' => 'nullable|integer|exists:employees,id',
            'currency' => 'sometimes|string|size:3',
            'imprest_limit' => $required . '|numeric|gt:0|max:9999999999999.99',
            'is_active' => 'sometimes|boolean',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->isMethod('POST'));
    }
}

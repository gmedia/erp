<?php

namespace App\Http\Requests\PostDatedCheck;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Validation\StrictPositiveInt;

/**
 * Validasi setor kliring giro pelanggan (T7B1-PR4, #1585).
 */
class DepositPostDatedCheckRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'deposited_at' => ['required', 'date'],
            'bank_account_id' => ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:accounts,id'],
        ];
    }
}

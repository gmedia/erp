<?php

namespace App\Http\Requests\Treasury;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Accounting\PostableAccountRule;

/**
 * Validasi bersama store & update kategori beban (T3B-PR1, #1036).
 *
 * `code` unik dan wajib saat store; saat update kode tidak boleh diubah (dibuang oleh controller).
 */
class SaveExpenseCategoryRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes|required';

        return [
            'code' => $isCreate ? ['required', 'string', 'max:32', 'bail', 'unique:expense_categories,code'] : 'missing',
            'name' => $required . '|string|max:120',
            'default_account_id' => ['nullable', 'integer', 'bail', PostableAccountRule::make()],
            'requires_receipt' => 'sometimes|boolean',
            'max_amount_per_claim' => ['nullable', 'numeric', 'min:0', 'regex:/\A\d{1,13}(\.\d{1,2})?\z/', 'max:9999999999999.99'],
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

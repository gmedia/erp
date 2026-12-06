<?php

namespace App\Http\Requests\Currencies;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class IndexCurrencyRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Tidak memakai aturan `string`: array pada query (?search[]=x) tetap 200, diabaikan oleh controller.
            'search' => ['nullable', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'is_base' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'string', Rule::in(['code', 'name', 'is_base', 'is_active', 'created_at'])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }
}

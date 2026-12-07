<?php

namespace App\Http\Requests\Companies;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Company;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class IndexCompanyRequest extends AuthorizedFormRequest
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
            'consolidation_method' => ['nullable', 'string', Rule::in(Company::CONSOLIDATION_METHODS)],
            'sort' => ['nullable', 'string', Rule::in(['code', 'name', 'consolidation_method', 'is_active', 'created_at'])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }
}

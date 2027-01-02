<?php

namespace App\Http\Requests\Budgets;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\BudgetRevision;
use Illuminate\Validation\Rule;

class IndexBudgetRevisionRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'budget_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(BudgetRevision::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}

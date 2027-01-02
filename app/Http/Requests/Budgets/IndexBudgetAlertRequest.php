<?php

namespace App\Http\Requests\Budgets;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\BudgetThresholdAlert;
use Illuminate\Validation\Rule;

class IndexBudgetAlertRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'budget_id' => ['nullable', 'integer', 'min:1'],
            'budget_line_id' => ['nullable', 'integer', 'min:1'],
            'threshold_percent' => ['nullable', 'integer', Rule::in(BudgetThresholdAlert::THRESHOLDS)],
            'status' => ['nullable', Rule::in(BudgetThresholdAlert::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}

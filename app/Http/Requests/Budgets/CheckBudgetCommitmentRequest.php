<?php

namespace App\Http\Requests\Budgets;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;

class CheckBudgetCommitmentRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'string', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'bail', 'integer', 'exists:branches,id'],
            'department_id' => ['nullable', 'bail', 'integer', 'exists:departments,id'],
            'exclude_purchase_request_id' => ['nullable', 'bail', 'integer', 'exists:purchase_requests,id'],
            'exclude_purchase_order_id' => ['nullable', 'bail', 'integer', 'exists:purchase_orders,id'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.account_id' => ['nullable', 'bail', 'integer', 'exists:accounts,id'],
            'lines.*.purchase_request_item_id' => ['nullable', 'bail', 'integer', 'exists:purchase_request_items,id'],
            'lines.*.quantity' => ['nullable', 'numeric', 'gt:0'],
            'lines.*.amount' => ['required', 'numeric', 'min:0'],
        ];
    }
}

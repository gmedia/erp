<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi query daftar paket langganan (T4A-PR1, #1075).
 */
class ListSubscriptionPlansRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['bail', 'nullable', 'string', 'max:100'],
            'is_active' => ['bail', 'nullable', 'boolean'],
            'billing_cycle' => ['bail', 'nullable', 'string', Rule::in(SaveSubscriptionPlanRequest::BILLING_INTERVALS)],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['bail', 'nullable', 'integer', 'min:1'],
        ];
    }
}

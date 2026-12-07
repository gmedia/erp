<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi query daftar langganan (T4A-PR2a, #1079).
 */
class ListCustomerSubscriptionsRequest extends AuthorizedFormRequest
{
    public const STATUSES = ['draft', 'trial', 'active', 'paused', 'past_due', 'cancelled', 'expired'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['bail', 'nullable', 'string', 'max:100'],
            'status' => ['bail', 'nullable', 'string', Rule::in(self::STATUSES)],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'plan_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['bail', 'nullable', 'integer', 'min:1'],
        ];
    }
}

<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi query daftar jadwal pendapatan ditangguhkan langganan (T4A-PR2b, #1090).
 */
class ListSubscriptionRevenueSchedulesRequest extends AuthorizedFormRequest
{
    public const STATUSES = ['pending', 'recognized', 'cancelled'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['bail', 'nullable', 'string', Rule::in(self::STATUSES)],
            'customer_subscription_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'subscription_billing_record_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'month_from' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'month_to' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', 'after_or_equal:month_from'],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['bail', 'nullable', 'integer', 'min:1'],
        ];
    }
}

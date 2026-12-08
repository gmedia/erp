<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi query daftar catatan penagihan langganan (T4A-PR2b, #1090).
 */
class ListSubscriptionBillingRecordsRequest extends AuthorizedFormRequest
{
    /** `failed` = turunan: `pending` tanpa faktur yang menyimpan pesan galat penagihan. */
    public const STATUSES = ['pending', 'failed', 'paid', 'overdue', 'cancelled'];

    public const BILLING_TYPES = ['recurring', 'prorated'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['bail', 'nullable', 'string', 'max:100'],
            'status' => ['bail', 'nullable', 'string', Rule::in(self::STATUSES)],
            'billing_type' => ['bail', 'nullable', 'string', Rule::in(self::BILLING_TYPES)],
            'customer_subscription_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'date_from' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'date_to' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['bail', 'nullable', 'integer', 'min:1'],
        ];
    }
}

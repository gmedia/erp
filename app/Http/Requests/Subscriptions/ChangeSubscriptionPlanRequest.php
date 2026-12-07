<?php

namespace App\Http\Requests\Subscriptions;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi ganti paket (`change-plan`) dan `preview-proration` (T4A-PR2a, #1079).
 * Cakupan cabang dicek di `authorize()` (404) sebelum validasi.
 */
class ChangeSubscriptionPlanRequest extends SubscriptionActionRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'subscription_plan_id' => [
                'bail', 'required', 'integer',
                Rule::exists('subscription_plans', 'id')->where('is_active', true),
            ],
            'quantity' => ['bail', 'nullable', 'regex:' . StoreCustomerSubscriptionRequest::QUANTITY_REGEX],
            'effective_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $quantity = $this->input('quantity');

                if ($quantity !== null && bccomp((string) $quantity, '0', 2) <= 0) {
                    $validator->errors()->add('quantity', __('subscription_plan.quantity_invalid'));
                }
            },
        ];
    }
}

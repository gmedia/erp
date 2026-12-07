<?php

namespace App\Http\Requests\Subscriptions;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi ubah langganan draft (T4A-PR2a, #1079). Cakupan cabang dicek di `authorize()` (404) sebelum validasi.
 *
 * `branch_id`, `customer_id`, dan `status` immutable: wajib `missing`. Atribut yang tidak dikirim tetap memakai
 * nilai saat ini (PUT parsial).
 */
class UpdateCustomerSubscriptionRequest extends SubscriptionActionRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['missing'],
            'customer_id' => ['missing'],
            'status' => ['missing'],
            'subscription_plan_id' => [
                'bail', 'sometimes', 'required', 'integer',
                Rule::exists('subscription_plans', 'id')->where('is_active', true),
            ],
            'quantity' => ['bail', 'sometimes', 'required', 'regex:' . StoreCustomerSubscriptionRequest::QUANTITY_REGEX],
            'start_date' => ['bail', 'sometimes', 'required', 'string', 'date_format:Y-m-d'],
            'auto_post_invoice' => ['bail', 'sometimes', 'required', 'boolean'],
            'recognize_deferred_revenue' => ['bail', 'sometimes', 'required', 'boolean'],
            'notes' => ['bail', 'sometimes', 'nullable', 'string', 'max:2000'],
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

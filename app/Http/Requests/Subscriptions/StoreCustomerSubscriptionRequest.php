<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi pembuatan langganan (T4A-PR2a, #1079).
 *
 * - Cabang target = cabang pengguna ber-scope (dipaksa) atau `branch_id` request (wajib untuk pengguna lintas cabang;
 *   `required` + pesan `subscription.branch_required` lewat `messages()`).
 * - `customer_id` harus milik cabang target (`Rule::exists(...)->where('branch_id', ...)`).
 * - `bail` mendahului aturan DB; kuantitas memakai regex ketat (tanpa notasi ilmiah) dan tanggal `Y-m-d`.
 */
class StoreCustomerSubscriptionRequest extends AuthorizedFormRequest
{
    public const QUANTITY_REGEX = '/\A\d{1,10}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $branchId = $this->targetBranchId();

        return [
            'branch_id' => [
                'bail',
                Rule::requiredIf(fn (): bool => $branchId === null),
                'nullable', 'integer', 'exists:branches,id',
            ],
            'customer_id' => [
                'bail', 'required', 'integer',
                Rule::exists('customers', 'id')->where('branch_id', $branchId ?? 0),
            ],
            'subscription_plan_id' => [
                'bail', 'required', 'integer',
                Rule::exists('subscription_plans', 'id')->where('is_active', true),
            ],
            'quantity' => ['bail', 'nullable', 'regex:' . self::QUANTITY_REGEX],
            'start_date' => ['bail', 'required', 'string', 'date_format:Y-m-d'],
            'status' => ['bail', 'nullable', 'string', Rule::in(['draft', 'trial'])],
            'auto_post_invoice' => ['bail', 'nullable', 'boolean'],
            'recognize_deferred_revenue' => ['bail', 'nullable', 'boolean'],
            'notes' => ['bail', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'branch_id.required' => __('subscription.branch_required'),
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

    public function targetBranchId(): ?int
    {
        $requested = $this->input('branch_id');
        $requestedId = is_scalar($requested) && ! is_bool($requested) && ctype_digit((string) $requested)
            ? (int) $requested
            : null;

        return app(BranchScopeResolver::class)->resolve(Auth::user(), $requestedId);
    }
}

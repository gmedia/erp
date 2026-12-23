<?php

namespace App\Http\Requests\Subscriptions;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Account;
use App\Models\SubscriptionPlan;
use App\Support\Accounting\PostableAccountRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi bersama store & update paket langganan (T4A-PR1, #1075).
 *
 * - Kolom NOT NULL memakai `sometimes|required` (null eksplisit ditolak 422).
 * - Uang memakai regex ketat (tanpa notasi ilmiah, maks 13 digit bulat + 2 desimal).
 * - `bail` mendahului setiap aturan DB agar input array/nested tidak pernah HTTP 500.
 * - Kode unik per perusahaan (kunci alami komposit `company_id` + `code`).
 */
class SaveSubscriptionPlanRequest extends AuthorizedFormRequest
{
    public const BILLING_INTERVALS = ['daily', 'weekly', 'monthly', 'quarterly', 'semi_annual', 'annual'];

    private const MONEY_REGEX = '/\A\d{1,13}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isCreate = $this->isMethod('POST');
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];

        return [
            'product_id' => ['bail', ...$required, 'integer', 'exists:products,id'],
            'name' => ['bail', ...$required, 'string', 'max:255'],
            'code' => [
                'bail', 'nullable', 'string', 'max:40', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/',
                Rule::unique('subscription_plans', 'code')
                    ->where('company_id', $this->targetCompanyId())
                    ->ignore($this->currentPlan()?->id),
            ],
            'billing_interval' => ['bail', ...$required, 'string', Rule::in(self::BILLING_INTERVALS)],
            'billing_interval_count' => ['bail', 'sometimes', 'required', 'integer', 'min:1', 'max:120'],
            'price' => ['bail', ...$required, 'numeric', 'min:0', 'regex:' . self::MONEY_REGEX],
            'setup_fee' => ['bail', 'sometimes', 'required', 'numeric', 'min:0', 'regex:' . self::MONEY_REGEX],
            'trial_days' => ['bail', 'sometimes', 'required', 'integer', 'min:0', 'max:3650'],
            'currency_id' => ['bail', 'nullable', 'integer', 'exists:currencies,id'],
            'tax_group_id' => ['bail', 'nullable', 'integer', 'exists:tax_groups,id'],
            'revenue_account_id' => ['bail', 'nullable', 'integer', PostableAccountRule::make()],
            'is_proratable' => ['sometimes', 'required', 'boolean'],
            'is_active' => ['sometimes', 'required', 'boolean'],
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

                $accountId = $this->input('revenue_account_id');

                if ($accountId === null) {
                    return;
                }

                $isRevenue = Account::query()->whereKey((int) $accountId)->where('type', 'revenue')->exists();

                if (! $isRevenue) {
                    $validator->errors()->add('revenue_account_id', __('subscription_plan.revenue_account_invalid'));
                }
            },
        ];
    }

    /**
     * Perusahaan target: paket yang diubah memakai perusahaannya sendiri (fallback atribut `$current`),
     * paket baru memakai perusahaan aktif, sama dengan yang disimpan controller.
     */
    private function targetCompanyId(): ?int
    {
        $current = $this->currentPlan();

        if ($current !== null) {
            return $current->company_id;
        }

        return app(CompanyScopeResolver::class)->resolve($this);
    }

    private function currentPlan(): ?SubscriptionPlan
    {
        $plan = $this->route('subscriptionPlan');

        return $plan instanceof SubscriptionPlan ? $plan : null;
    }
}

<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Validasi pratinjau harga paket (T4A-PR1, #1075). Seluruh input query bersifat opsional.
 *
 * `quantity` hanya menerima string desimal biasa: notasi ilmiah (`1e4`), array, dan bool ditolak 422.
 * Pelanggan di luar cabang pengguna ber-scope ditolak dengan pesan generik (anti-oracle lintas cabang).
 */
class PreviewSubscriptionPlanPriceRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $scopedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);

        return [
            'customer_id' => [
                'bail', 'nullable', 'integer',
                Rule::exists('customers', 'id')->where(
                    fn ($query) => $scopedBranchId === null ? $query : $query->where('branch_id', $scopedBranchId),
                ),
            ],
            'quantity' => ['bail', 'nullable', 'string', 'regex:/\A\d{1,10}(\.\d{1,2})?\z/'],
            'effective_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function ($validator): void {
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

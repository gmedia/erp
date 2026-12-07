<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\SubscriptionPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Paket langganan (T4A-PR1, #1075). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 *
 * @property SubscriptionPlan $resource
 *
 * @mixin SubscriptionPlan
 */
class SubscriptionPlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $plan = $this->resource;

        return [
            'id' => $plan->id,
            'ulid' => $plan->ulid,
            'company_id' => $plan->company_id,
            'code' => $plan->code,
            'name' => $plan->name,
            'product_id' => $plan->product_id,
            'billing_interval' => $plan->billing_interval,
            'billing_interval_count' => $plan->billing_interval_count,
            'price' => $plan->price,
            'setup_fee' => $plan->setup_fee,
            'trial_days' => $plan->trial_days,
            'currency_id' => $plan->currency_id,
            'tax_group_id' => $plan->tax_group_id,
            'revenue_account_id' => $plan->revenue_account_id,
            'is_proratable' => (bool) $plan->is_proratable,
            'is_active' => (bool) $plan->is_active,
            'product' => $plan->relationLoaded('product') ? $plan->product->only(['id', 'name']) : null,
            'currency' => $plan->relationLoaded('currency') ? $plan->currency?->only(['id', 'code']) : null,
            'tax_group' => $plan->relationLoaded('taxGroup') ? $plan->taxGroup?->only(['id', 'code', 'name']) : null,
            'revenue_account' => $plan->relationLoaded('revenueAccount') ? $plan->revenueAccount?->only(['id', 'code', 'name']) : null,
            'customer_subscriptions_count' => $this->whenCounted('customerSubscriptions'),
            'created_at' => $plan->created_at?->toIso8601String(),
            'updated_at' => $plan->updated_at?->toIso8601String(),
        ];
    }
}

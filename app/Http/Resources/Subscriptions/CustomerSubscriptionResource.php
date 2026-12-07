<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\CustomerSubscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Langganan pelanggan (T4A-PR2a, #1079). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 *
 * @property CustomerSubscription $resource
 *
 * @mixin CustomerSubscription
 */
class CustomerSubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $subscription = $this->resource;

        return [
            'id' => $subscription->id,
            'ulid' => $subscription->ulid,
            'subscription_number' => $subscription->subscription_number,
            'company_id' => $subscription->company_id,
            'branch_id' => $subscription->branch_id,
            'customer_id' => $subscription->customer_id,
            'subscription_plan_id' => $subscription->subscription_plan_id,
            'currency_id' => $subscription->currency_id,
            'status' => $subscription->status,
            'quantity' => $subscription->quantity,
            'unit_price' => $subscription->unit_price,
            'start_date' => $subscription->start_date->toDateString(),
            'end_date' => $subscription->end_date?->toDateString(),
            'next_billing_date' => $subscription->next_billing_date->toDateString(),
            'paused_at' => $subscription->paused_at?->toIso8601String(),
            'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),
            'auto_post_invoice' => (bool) $subscription->auto_post_invoice,
            'recognize_deferred_revenue' => (bool) $subscription->recognize_deferred_revenue,
            'notes' => $subscription->notes,
            'customer' => $subscription->relationLoaded('customer') ? $subscription->customer->only(['id', 'name']) : null,
            'plan' => $subscription->relationLoaded('subscriptionPlan')
                ? $subscription->subscriptionPlan->only(['id', 'ulid', 'code', 'name', 'billing_interval'])
                : null,
            'branch' => $subscription->relationLoaded('branch') ? $subscription->branch?->only(['id', 'name']) : null,
            'billing_records_count' => $this->whenCounted('billingRecords'),
            'created_at' => $subscription->created_at?->toIso8601String(),
            'updated_at' => $subscription->updated_at?->toIso8601String(),
        ];
    }
}

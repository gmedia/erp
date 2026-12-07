<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\SubscriptionRevenueSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jadwal pengakuan pendapatan ditangguhkan langganan (T4A-PR2b, #1090).
 *
 * @property SubscriptionRevenueSchedule $resource
 *
 * @mixin SubscriptionRevenueSchedule
 */
class SubscriptionRevenueScheduleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $schedule = $this->resource;

        return [
            'id' => $schedule->id,
            'ulid' => $schedule->ulid,
            'company_id' => $schedule->company_id,
            'branch_id' => $schedule->branch_id,
            'subscription_billing_record_id' => $schedule->subscription_billing_record_id,
            'customer_subscription_id' => $schedule->customer_subscription_id,
            'recognition_month' => $schedule->recognition_month->toDateString(),
            'amount' => $schedule->amount,
            'currency_id' => $schedule->currency_id,
            'exchange_rate' => $schedule->exchange_rate,
            'status' => $schedule->status,
            'journal_entry_id' => $schedule->journal_entry_id,
            'recognized_at' => $schedule->recognized_at?->toIso8601String(),
            'recognized_by' => $schedule->recognized_by,
            'subscription_number' => $schedule->relationLoaded('customerSubscription') ? $schedule->customerSubscription->subscription_number : null,
            'created_at' => $schedule->created_at?->toIso8601String(),
            'updated_at' => $schedule->updated_at?->toIso8601String(),
        ];
    }
}

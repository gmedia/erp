<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\SubscriptionBillingRecord;
use App\Services\Subscriptions\SubscriptionMrrCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Catatan penagihan langganan (T4A-PR2b, #1090). `ulid` = kunci URL publik; `id` untuk FK (Rule 10).
 *
 * @property SubscriptionBillingRecord $resource
 *
 * @mixin SubscriptionBillingRecord
 */
class SubscriptionBillingRecordResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $record = $this->resource;
        $subscription = $record->relationLoaded('customerSubscription') ? $record->customerSubscription : null;
        $invoice = $record->relationLoaded('customerInvoice') ? $record->customerInvoice : null;

        return [
            'id' => $record->id,
            'ulid' => $record->ulid,
            'company_id' => $record->company_id,
            'branch_id' => $record->branch_id,
            'customer_subscription_id' => $record->customer_subscription_id,
            'customer_invoice_id' => $record->customer_invoice_id,
            'idempotency_key' => $record->idempotency_key,
            'billing_type' => $record->prorated_amount !== null ? 'prorated' : 'recurring',
            'period_start' => $record->billing_period_start->toDateString(),
            'period_end' => $record->billing_period_end->toDateString(),
            'amount' => $record->amount,
            'tax_amount' => $record->tax_amount,
            'discount_amount' => $record->discount_amount,
            'total' => $record->total,
            'prorated_amount' => $record->prorated_amount,
            'status' => $record->status,
            'is_failed' => SubscriptionMrrCalculator::isFailed($record),
            'error_message' => $record->error_message,
            'billed_at' => $record->billed_at?->toIso8601String(),
            'paid_at' => $record->paid_at?->toIso8601String(),
            'subscription' => $subscription === null ? null : [
                'id' => $subscription->id,
                'ulid' => $subscription->ulid,
                'subscription_number' => $subscription->subscription_number,
                'customer_name' => $subscription->relationLoaded('customer') ? $subscription->customer->name : null,
            ],
            'invoice' => $invoice === null ? null : [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'status' => $invoice->status,
                'journal_entry_id' => $invoice->journal_entry_id,
            ],
            'created_at' => $record->created_at?->toIso8601String(),
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Actions\Subscriptions;

use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionRevenueSchedule;
use Illuminate\Support\Facades\DB;

/**
 * Sinkron siklus hidup AR ke penagihan langganan (T4A-PR2b, #1090). Tidak menyentuh logika posting AR.
 *
 * - Faktur `paid` -> rekaman `paid` (+ `paid_at`); langganan `past_due` tanpa tagihan belum lunas lain kembali `active`.
 * - Faktur `cancelled`/`void` -> rekaman `cancelled`; jadwal pendapatan `pending` dibatalkan (yang sudah diakui tetap).
 * - Faktur kembali tertagih (`sent`/`partially_paid`/`overdue`) dari `paid` -> rekaman `pending` / `overdue`.
 *
 * Idempoten: dipanggil berulang dengan status yang sama tidak mengubah apa pun.
 */
class SyncSubscriptionBillingFromInvoiceAction
{
    /** @var list<string> */
    private const UNPAID_RECORD_STATUSES = ['pending', 'overdue'];

    public function execute(CustomerInvoice $invoice): void
    {
        $records = SubscriptionBillingRecord::query()->where('customer_invoice_id', $invoice->id)->get();

        if ($records->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($invoice, $records): void {
            foreach ($records as $record) {
                match (true) {
                    $invoice->status === 'paid' => $this->markPaid($record),
                    in_array($invoice->status, ['cancelled', 'void'], true) => $this->markCancelled($record),
                    in_array($invoice->status, ['sent', 'partially_paid', 'overdue'], true) => $this->markCollectible($record, $invoice),
                    default => null,
                };
            }
        });
    }

    private function markPaid(SubscriptionBillingRecord $record): void
    {
        if ($record->status !== 'paid') {
            $record->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        }

        $this->restoreSubscription($record->customer_subscription_id);
    }

    private function markCancelled(SubscriptionBillingRecord $record): void
    {
        if ($record->status !== 'cancelled') {
            $record->forceFill(['status' => 'cancelled'])->save();
        }

        SubscriptionRevenueSchedule::query()
            ->where('subscription_billing_record_id', $record->id)
            ->where('status', SubscriptionRevenueSchedule::STATUS_PENDING)
            ->update(['status' => SubscriptionRevenueSchedule::STATUS_CANCELLED, 'updated_at' => now()]);

        $this->restoreSubscription($record->customer_subscription_id);
    }

    private function markCollectible(SubscriptionBillingRecord $record, CustomerInvoice $invoice): void
    {
        $target = $invoice->status === 'overdue' ? 'overdue' : 'pending';

        if ($record->status === 'paid' || ($record->status === 'overdue' && $target === 'pending' && ! $invoice->due_date->isPast())) {
            $record->forceFill(['status' => $target, 'paid_at' => null])->save();
        }
    }

    /**
     * Langganan `past_due` kembali `active` bila tidak ada lagi tagihan berfaktur yang belum lunas.
     */
    private function restoreSubscription(int $subscriptionId): void
    {
        $subscription = CustomerSubscription::query()->whereKey($subscriptionId)->lockForUpdate()->first();

        if ($subscription === null || $subscription->status !== 'past_due') {
            return;
        }

        $hasUnpaid = SubscriptionBillingRecord::query()
            ->where('customer_subscription_id', $subscriptionId)
            ->whereNotNull('customer_invoice_id')
            ->whereIn('status', self::UNPAID_RECORD_STATUSES)
            ->exists();

        if (! $hasUnpaid) {
            $subscription->forceFill(['status' => 'active'])->save();
        }
    }
}

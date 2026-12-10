<?php

declare(strict_types=1);

namespace App\Actions\PaymentGateway;

use App\Actions\Subscriptions\SyncSubscriptionBillingFromInvoiceAction;
use App\Models\CustomerInvoice;
use App\Models\PaymentIntent;
use App\Models\SubscriptionBillingRecord;

/**
 * Sinkron pelunasan payment gateway ke siklus langganan (T5B-PG-PR6, #1212).
 *
 * Tidak menduplikasi logika modul Subscriptions: pemulihan `past_due` -> `active` dan penandaan rekaman
 * penagihan `paid` tetap milik {@see SyncSubscriptionBillingFromInvoiceAction} (idempoten, mengunci baris,
 * dan menolak pemulihan selama masih ada tagihan berfaktur lain yang belum lunas). `next_billing_date`
 * sengaja TIDAK disentuh: siklus sudah dimajukan oleh GenerateSubscriptionInvoiceAction saat faktur terbit.
 * Action ini menjadi jalur eksplisit/replay bila observer faktur tidak terpicu (mis. faktur sudah `paid`
 * sebelum intent diselesaikan).
 */
class SyncSubscriptionPaymentSettlementAction
{
    public function __construct(
        private readonly SyncSubscriptionBillingFromInvoiceAction $syncBilling,
    ) {}

    /**
     * @return bool true bila sinkron dijalankan (faktur langganan berstatus lunas milik langganan intent)
     */
    public function execute(PaymentIntent $intent): bool
    {
        if ($intent->customer_subscription_id === null || $intent->customer_invoice_id === null) {
            return false;
        }

        $invoice = CustomerInvoice::query()->find($intent->customer_invoice_id);

        if ($invoice === null || $invoice->status !== 'paid') {
            return false;
        }

        $belongsToSubscription = SubscriptionBillingRecord::query()
            ->where('customer_invoice_id', $invoice->id)
            ->where('customer_subscription_id', $intent->customer_subscription_id)
            ->exists();

        if (! $belongsToSubscription) {
            return false;
        }

        $this->syncBilling->execute($invoice);

        return true;
    }
}

<?php

namespace App\Observers;

use App\Actions\Subscriptions\SyncSubscriptionBillingFromInvoiceAction;
use App\Models\CustomerInvoice;

/**
 * Menjaga penagihan langganan sinkron dengan transisi status faktur penjualan (T4A-PR2b, #1090).
 *
 * Hanya bereaksi pada perubahan `status`; faktur non-langganan keluar cepat (satu query indeks) di dalam action.
 */
class CustomerInvoiceSubscriptionObserver
{
    public function __construct(private readonly SyncSubscriptionBillingFromInvoiceAction $sync) {}

    public function updated(CustomerInvoice $invoice): void
    {
        if ($invoice->wasChanged('status')) {
            $this->sync->execute($invoice);
        }
    }
}

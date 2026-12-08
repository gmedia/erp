<?php

namespace App\Observers;

use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\IntercompanyTransaction;
use App\Models\ProductionOrder;
use App\Models\SalesOrder;
use App\Models\SubscriptionBillingRecord;
use App\Services\Webhooks\DomainEventWebhookPublisher;
use Illuminate\Database\Eloquent\Model;

/**
 * Mendeteksi transisi domain dan menyerahkannya ke {@see DomainEventWebhookPublisher} (T4E-PR3, #1122).
 *
 * Hanya bereaksi pada TRANSISI (`wasChanged`), bukan setiap penyimpanan; tidak ada HTTP di sini.
 * Milestone proyek tidak lewat observer: penandaan `billed` memakai UPDATE massal (tanpa event model)
 * sehingga dipicu eksplisit dari BillProjectAction.
 */
class DomainWebhookBridgeObserver
{
    public function __construct(private readonly DomainEventWebhookPublisher $publisher) {}

    public function saved(Model $model): void
    {
        match (true) {
            $model instanceof SalesOrder => $this->salesOrder($model),
            $model instanceof DeliveryOrder => $this->deliveryOrder($model),
            $model instanceof CustomerInvoice => $this->customerInvoice($model),
            $model instanceof SubscriptionBillingRecord => $this->subscriptionRecord($model),
            $model instanceof ProductionOrder => $this->productionOrder($model),
            $model instanceof IntercompanyTransaction => $this->intercompany($model),
            default => null,
        };
    }

    private function salesOrder(SalesOrder $order): void
    {
        if ($order->wasChanged('status') && $order->status === SalesOrder::STATUS_CONFIRMED) {
            $this->publisher->salesOrderConfirmed($order);
        }
    }

    private function deliveryOrder(DeliveryOrder $delivery): void
    {
        if ($delivery->wasChanged('status') && $delivery->status === DeliveryOrder::STATUS_DISPATCHED) {
            $this->publisher->deliveryOrderDispatched($delivery);
        }
    }

    private function customerInvoice(CustomerInvoice $invoice): void
    {
        // "Posted" = jurnal AR terbentuk (journal_entry_id terisi pertama kali).
        if ($invoice->wasChanged('journal_entry_id') && $invoice->journal_entry_id !== null) {
            $this->publisher->customerInvoicePosted($invoice);
        }

        if ($invoice->wasChanged('status') && $invoice->status === 'paid') {
            $this->publisher->customerInvoicePaid($invoice);
        }
    }

    private function subscriptionRecord(SubscriptionBillingRecord $record): void
    {
        // Catatan kegagalan penagihan (tanpa faktur) bukan "invoiced".
        if ($record->customer_invoice_id !== null && ($record->wasRecentlyCreated || $record->wasChanged('customer_invoice_id'))) {
            $this->publisher->subscriptionInvoiced($record);
        }
    }

    private function productionOrder(ProductionOrder $order): void
    {
        if ($order->wasChanged('status') && $order->status === ProductionOrder::STATUS_COMPLETED) {
            $this->publisher->productionOrderCompleted($order);
        }
    }

    private function intercompany(IntercompanyTransaction $transaction): void
    {
        if ($transaction->wasChanged('status') && $transaction->status === IntercompanyTransaction::STATUS_POSTED) {
            $this->publisher->intercompanyPosted($transaction);
        }
    }
}

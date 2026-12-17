<?php

namespace App\Observers;

use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\IntercompanyTransaction;
use App\Models\ProductionOrder;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\SubscriptionBillingRecord;
use App\Models\SupplierBill;
use App\Models\WarehouseReorderPoint;
use App\Services\Webhooks\DomainEventWebhookPublisher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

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
            $model instanceof SupplierBill => $this->supplierBill($model),
            $model instanceof PurchaseOrder => $this->purchaseOrder($model),
            $model instanceof StockMovement => $this->stockMovement($model),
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

    private function supplierBill(SupplierBill $bill): void
    {
        // "Confirmed" = jurnal AP terbentuk (journal_entry_id terisi pertama kali).
        // Tagihan yang ditahan 3-way match (journal_entry_id null) tidak pernah memicu event ini.
        if ($bill->wasChanged('journal_entry_id') && $bill->journal_entry_id !== null) {
            $this->publisher->supplierBillConfirmed($bill);
        }
    }

    private function purchaseOrder(PurchaseOrder $order): void
    {
        if ($order->wasChanged('status') && in_array($order->status, ['approved', 'confirmed'], true)) {
            $this->publisher->purchaseOrderApproved($order);
        }
    }

    private function stockMovement(StockMovement $movement): void
    {
        $point = WarehouseReorderPoint::query()
            ->where('warehouse_id', $movement->warehouse_id)
            ->where('product_id', $movement->product_id)
            ->where('is_active', true)
            ->first();

        if ($point === null) {
            return;
        }

        $reorderLevel = bcadd((string) $point->min_qty, '0', 4);

        if (bccomp($reorderLevel, '0', 4) <= 0) {
            return;
        }

        if ($movement->wasRecentlyCreated) {
            $previous = StockMovement::query()
                ->where('warehouse_id', $movement->warehouse_id)
                ->where('product_id', $movement->product_id)
                ->where(function ($query) use ($movement): void {
                    $query->where('moved_at', '<', $movement->moved_at)
                        ->orWhere(function ($tie) use ($movement): void {
                            $tie->where('moved_at', $movement->moved_at)
                                ->where('id', '<', $movement->id);
                        });
                })
                ->orderByDesc('moved_at')
                ->orderByDesc('id')
                ->value('balance_after');

            $previousBalance = $previous !== null ? (string) $previous : '0';
        } elseif ($movement->wasChanged('balance_after')) {
            $previousBalance = (string) ($movement->getOriginal('balance_after') ?? '0');
        } else {
            return;
        }

        $previousBalance = bcadd($previousBalance, '0', 4);
        $currentBalance = bcadd((string) $movement->balance_after, '0', 4);

        if (bccomp($previousBalance, $reorderLevel, 4) <= 0 || bccomp($currentBalance, $reorderLevel, 4) > 0) {
            return;
        }

        $companyId = (int) ($point->company_id
            ?? $movement->company_id
            ?? StockMovement::companyIdFromWarehouse((int) $movement->warehouse_id)
            ?? 0);

        if ($companyId === 0) {
            return;
        }

        $date = ($movement->moved_at ?? now())->format('Y-m-d');
        $idempotencyKey = sprintf(
            'stock.below_reorder:%d:%d:%d:%s',
            $companyId,
            (int) $movement->warehouse_id,
            (int) $movement->product_id,
            $date,
        );

        if (! Cache::add($idempotencyKey, true, now()->endOfDay())) {
            return;
        }

        $this->publisher->stockBelowReorder($movement, $point, $idempotencyKey);
    }
}

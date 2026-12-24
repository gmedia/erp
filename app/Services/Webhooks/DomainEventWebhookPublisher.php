<?php

namespace App\Services\Webhooks;

use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\IntercompanyTransaction;
use App\Models\ProductionOrder;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\SubscriptionBillingRecord;
use App\Models\SupplierBill;
use App\Models\WarehouseReorderPoint;
use App\Services\Bpa\BpaExecutionContext;
use App\Support\DomainEvents\ErpDomainEvent;
use App\Support\Webhooks\WebhookEvents;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Jembatan event domain -> webhook (T4E-PR3, #1122) dan bus ErpDomainEvent (T8B-BPA1, #1636).
 *
 * - Memanggil {@see WebhookDispatcher} dan memancarkan {@see ErpDomainEvent} HANYA di dalam
 *   `DB::afterCommit`: transaksi yang di-rollback tidak pernah menghasilkan event domain.
 * - Endpoint ditentukan oleh `company_id` RECORD SUMBER (event Perusahaan A tak pernah menjangkau endpoint B).
 * - Payload hanya field daftar-putih {@see WebhookPayloadSerializer::ALLOWED_FIELDS}; tidak ada `toArray()`.
 * - Kegagalan bridge dilaporkan (`report()`) dan TIDAK PERNAH menggagalkan transaksi bisnis.
 */
class DomainEventWebhookPublisher
{
    public function __construct(
        private readonly WebhookDispatcher $dispatcher,
        private readonly ?WebhookPayloadSerializer $serializer = null,
    ) {}

    public function salesOrderConfirmed(SalesOrder $order): void
    {
        $this->publish(WebhookEvents::SALES_ORDER_CONFIRMED, $order->company_id, $order->branch_id, $order, 'sales_order.confirmed:' . $order->ulid);
    }

    public function deliveryOrderDispatched(DeliveryOrder $delivery): void
    {
        $this->publish(WebhookEvents::DELIVERY_ORDER_DISPATCHED, $delivery->company_id, $delivery->branch_id, $delivery, 'delivery_order.dispatched:' . $delivery->ulid);
    }

    public function customerInvoicePosted(CustomerInvoice $invoice): void
    {
        $this->publish(WebhookEvents::CUSTOMER_INVOICE_POSTED, $invoice->company_id, $invoice->branch_id, $invoice, 'customer_invoice.posted:' . $invoice->id);
    }

    public function customerInvoicePaid(CustomerInvoice $invoice): void
    {
        // Faktur dapat turun-naik status pelunasan; stempel waktu membedakan kejadian lunas yang sah berbeda.
        $stamp = $invoice->updated_at?->getTimestamp() ?? 0;

        $this->publish(WebhookEvents::CUSTOMER_INVOICE_PAID, $invoice->company_id, $invoice->branch_id, $invoice, "customer_invoice.paid:{$invoice->id}:{$stamp}");
    }

    public function subscriptionInvoiced(SubscriptionBillingRecord $record): void
    {
        $this->publish(WebhookEvents::SUBSCRIPTION_INVOICED, $record->company_id, $record->branch_id, $record, 'subscription.invoiced:' . $record->ulid);
    }

    public function productionOrderCompleted(ProductionOrder $order): void
    {
        $this->publish(WebhookEvents::PRODUCTION_ORDER_COMPLETED, $order->company_id, $order->branch_id, $order, 'production_order.completed:' . $order->ulid);
    }

    public function projectMilestoneBilled(Project $project, ProjectMilestone $milestone): void
    {
        $this->publish(
            WebhookEvents::PROJECT_MILESTONE_BILLED,
            $project->company_id,
            $project->branch_id,
            [
                'ulid' => $milestone->ulid,
                'project_ulid' => $project->ulid,
                'project_number' => $project->project_number,
                'sales_order_id' => $project->sales_order_id,
                'sequence' => $milestone->sequence,
                'amount' => $milestone->amount,
                'status' => $milestone->status,
                'customer_invoice_id' => $milestone->customer_invoice_id,
                'branch_id' => $project->branch_id,
            ],
            // Milestone bisa ditagih ulang setelah faktur drafnya dihapus atau dibatalkan (#2032): tiap faktur satu kejadian.
            "project.milestone_billed:{$milestone->ulid}:{$milestone->customer_invoice_id}",
        );
    }

    /**
     * Satu event per perusahaan peserta; masing-masing hanya memuat jurnal cermin perusahaannya sendiri,
     * sehingga endpoint sebuah perusahaan tidak pernah melihat nomor jurnal perusahaan lawan.
     */
    public function intercompanyPosted(IntercompanyTransaction $transaction): void
    {
        $transaction->loadMissing(['sourceJournalEntry', 'targetJournalEntry']);

        $sides = [
            [$transaction->source_company_id, $transaction->source_branch_id, $transaction->sourceJournalEntry],
            [$transaction->target_company_id, $transaction->target_branch_id, $transaction->targetJournalEntry],
        ];

        foreach ($sides as [$companyId, $branchId, $journal]) {
            $this->publish(
                WebhookEvents::INTERCOMPANY_POSTED,
                $companyId,
                $branchId,
                [
                    'entry_number' => $journal?->entry_number,
                    'entry_date' => $journal?->entry_date,
                    'status' => 'posted',
                    'journal_type' => $journal?->journal_type,
                    'branch_id' => $branchId,
                    'transaction_number' => $transaction->transaction_number,
                    'transaction_type' => $transaction->transaction_type,
                    'amount' => $transaction->amount,
                ],
                "intercompany.posted:{$transaction->ulid}:{$companyId}",
            );
        }
    }

    public function supplierBillConfirmed(SupplierBill $bill): void
    {
        $this->publish(
            WebhookEvents::SUPPLIER_BILL_CONFIRMED,
            $bill->company_id,
            $bill->branch_id,
            $bill,
            'supplier_bill.confirmed:' . $bill->ulid,
        );
    }

    public function purchaseOrderApproved(PurchaseOrder $order): void
    {
        $branchId = $order->getAttribute('branch_id') ?? $order->warehouse->branch_id;

        $this->publish(
            WebhookEvents::PURCHASE_ORDER_APPROVED,
            $order->company_id,
            $branchId,
            $order,
            'purchase_order.approved:' . $order->ulid,
        );
    }

    public function stockBelowReorder(StockMovement $movement, WarehouseReorderPoint $point, string $idempotencyKey): void
    {
        $companyId = $point->company_id
            ?? $movement->company_id
            ?? StockMovement::companyIdFromWarehouse((int) $movement->warehouse_id);

        if ($companyId === null) {
            return;
        }

        $branchId = $point->branch_id ?? $movement->warehouse->branch_id;

        $this->publish(
            WebhookEvents::STOCK_BELOW_REORDER,
            $companyId,
            $branchId,
            [
                'product_id' => $movement->product_id,
                'warehouse_id' => $movement->warehouse_id,
                'branch_id' => $branchId,
                'balance_after' => $movement->balance_after,
                'on_hand_qty' => $movement->balance_after,
                'min_qty' => $point->min_qty,
                'reorder_level' => $point->min_qty,
                'movement_type' => $movement->movement_type,
                'quantity_in' => $movement->quantity_in,
                'quantity_out' => $movement->quantity_out,
                'moved_at' => $movement->moved_at,
            ],
            $idempotencyKey,
            StockMovement::class,
            $movement->id,
        );
    }

    /**
     * Titik masuk listener `erp.domain_event`: menerima amplop objek atau kontrak array
     * `[eventName, companyId, branchId, payload, idempotencyKey]` dari modul lain.
     */
    public function handleDomainEvent(ErpDomainEvent|string $event, mixed ...$args): void
    {
        if ($event instanceof ErpDomainEvent) {
            DB::afterCommit(fn () => $this->safely(fn () => $this->dispatcher->dispatchEvent(
                $event->eventName,
                $event->companyId,
                $event->branchId,
                $event->payload,
                $event->idempotencyKey,
            )));

            return;
        }

        if (! WebhookEvents::isAllowed($event)) {
            return;
        }

        $companyId = $args[0] ?? null;
        $branchId = $args[1] ?? null;
        $payload = $args[2] ?? [];
        $idempotencyKey = $args[3] ?? null;

        if (! is_int($companyId) && ! is_string($companyId)) {
            return;
        }

        $this->publish(
            $event,
            $companyId,
            is_int($branchId) || is_string($branchId) ? $branchId : null,
            is_array($payload) ? $payload : [],
            is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : $event . ':' . uniqid('', true),
        );
    }

    /**
     * @param  Model|array<string, mixed>  $subject
     */
    private function publish(string $event, int|string|null $companyId, int|string|null $branchId, Model|array $subject, string $idempotencyKey, ?string $subjectType = null, int|string|null $subjectId = null, ?string $subjectUlid = null): void
    {
        // Tanpa perusahaan sumber tidak ada lingkup tenant yang sah: jangan kirim ke siapa pun.
        if ($companyId === null) {
            return;
        }

        $companyId = (int) $companyId;
        $branchId = $branchId !== null ? (int) $branchId : null;
        $occurredAt = CarbonImmutable::now();
        $hopDepth = app(BpaExecutionContext::class)->currentDepth();

        DB::afterCommit(function () use ($event, $companyId, $branchId, $subject, $idempotencyKey, $occurredAt, $hopDepth, $subjectType, $subjectId, $subjectUlid): void {
            $this->safely(fn () => $this->dispatcher->dispatchEvent(
                $event,
                $companyId,
                $branchId,
                $subject,
                $idempotencyKey,
            ));

            $this->safely(fn () => Event::dispatch($this->envelope(
                $event,
                $companyId,
                $branchId,
                $subject,
                $idempotencyKey,
                $occurredAt,
                $hopDepth,
                $subjectType,
                $subjectId,
                $subjectUlid,
            )));
        });
    }

    /**
     * @param  Model|array<string, mixed>  $subject
     */
    private function envelope(
        string $event,
        int $companyId,
        ?int $branchId,
        Model|array $subject,
        string $idempotencyKey,
        CarbonImmutable $occurredAt,
        int $hopDepth,
        ?string $subjectType,
        int|string|null $subjectId,
        ?string $subjectUlid,
    ): ErpDomainEvent {
        if ($subject instanceof Model) {
            $subjectType ??= $subject->getMorphClass();

            if ($subjectId === null) {
                $key = $subject->getKey();
                $subjectId = is_int($key) || is_string($key) ? $key : null;
            }

            if ($subjectUlid === null) {
                $ulid = $subject->getAttribute('ulid');
                $subjectUlid = is_string($ulid) ? $ulid : null;
            }
        } elseif (is_array($subject)) {
            $subjectType ??= is_string($subject['subject_type'] ?? null) ? $subject['subject_type'] : null;

            if ($subjectId === null) {
                $id = $subject['subject_id'] ?? null;
                $subjectId = is_int($id) || is_string($id) ? $id : null;
            }

            $subjectUlid ??= is_string($subject['subject_ulid'] ?? null) ? $subject['subject_ulid'] : null;
        }

        return new ErpDomainEvent(
            eventName: $event,
            companyId: $companyId,
            branchId: $branchId,
            subjectType: $subjectType,
            subjectId: $subjectId,
            subjectUlid: $subjectUlid,
            payload: $this->serializer()->data($event, $subject),
            idempotencyKey: $idempotencyKey,
            hopDepth: $hopDepth,
            occurredAt: $occurredAt,
        );
    }

    private function serializer(): WebhookPayloadSerializer
    {
        return $this->serializer ?? app(WebhookPayloadSerializer::class);
    }

    private function safely(Closure $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}

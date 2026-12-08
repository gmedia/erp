<?php

namespace App\Services\Webhooks;

use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\IntercompanyTransaction;
use App\Models\ProductionOrder;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\SalesOrder;
use App\Models\SubscriptionBillingRecord;
use App\Support\Webhooks\WebhookEvents;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Jembatan event domain -> webhook (T4E-PR3, #1122) untuk 8 event bisnis.
 *
 * - Hanya memanggil {@see WebhookDispatcher}: membuat baris `webhook_deliveries` + antre job `afterCommit`.
 *   TIDAK ADA HTTP sinkron di dalam transaksi DB.
 * - Endpoint ditentukan oleh `company_id` RECORD SUMBER (event Perusahaan A tak pernah menjangkau endpoint B).
 * - Payload hanya field daftar-putih {@see WebhookPayloadSerializer::ALLOWED_FIELDS}; tidak ada `toArray()`.
 * - Kegagalan bridge dilaporkan (`report()`) dan TIDAK PERNAH menggagalkan transaksi bisnis.
 */
class DomainEventWebhookPublisher
{
    public function __construct(private readonly WebhookDispatcher $dispatcher) {}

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
            'project.milestone_billed:' . $milestone->ulid,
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

    /**
     * @param  Model|array<string, mixed>  $subject
     */
    private function publish(string $event, int|string|null $companyId, int|string|null $branchId, Model|array $subject, string $idempotencyKey): void
    {
        // Tanpa perusahaan sumber tidak ada lingkup tenant yang sah: jangan kirim ke siapa pun.
        if ($companyId === null) {
            return;
        }

        $this->safely(fn () => $this->dispatcher->dispatchEvent(
            $event,
            (int) $companyId,
            $branchId !== null ? (int) $branchId : null,
            $subject,
            $idempotencyKey,
        ));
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

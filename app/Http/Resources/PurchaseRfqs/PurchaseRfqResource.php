<?php

namespace App\Http\Resources\PurchaseRfqs;

use App\Models\Branch;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRfq;
use App\Models\PurchaseRfqItem;
use App\Models\PurchaseRfqQuote;
use App\Models\PurchaseRfqSupplier;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PurchaseRfq $resource
 */
class PurchaseRfqResource extends JsonResource
{
    public function toArray($request): array
    {
        $rfq = $this->resource;
        /** @var Branch|null $branch */
        $branch = $rfq->branch;
        /** @var PurchaseRequest|null $purchaseRequest */
        $purchaseRequest = $rfq->purchaseRequest;
        /** @var Supplier|null $awardedSupplier */
        $awardedSupplier = $rfq->awardedSupplier;
        /** @var PurchaseOrder|null $awardedPurchaseOrder */
        $awardedPurchaseOrder = $rfq->awardedPurchaseOrder;
        /** @var User|null $creator */
        $creator = $rfq->creator;
        /** @var User|null $updater */
        $updater = $rfq->updater;

        $items = [];

        if ($rfq->relationLoaded('items')) {
            /** @var EloquentCollection<int, PurchaseRfqItem> $rfqItems */
            $rfqItems = $rfq->items;
            $items = $rfqItems
                ->map(fn (PurchaseRfqItem $item): array => [
                    'id' => $item->id,
                    'purchase_rfq_id' => $item->purchase_rfq_id,
                    'product_id' => $item->product_id,
                    'unit_id' => $item->unit_id,
                    'description' => $item->description,
                    'quantity' => (string) $item->quantity,
                    'target_unit_price' => $item->target_unit_price !== null ? (string) $item->target_unit_price : null,
                    'notes' => $item->notes,
                    'product' => $item->product !== null ? [
                        'id' => $item->product->id,
                        'ulid' => $item->product->ulid,
                        'code' => $item->product->code,
                        'name' => $item->product->name,
                    ] : null,
                    'unit' => $item->unit !== null ? [
                        'id' => $item->unit->id,
                        'name' => $item->unit->name,
                        'symbol' => $item->unit->symbol,
                    ] : null,
                    'created_at' => $item->created_at?->toIso8601String(),
                    'updated_at' => $item->updated_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        $quotePayloads = [];

        if ($rfq->relationLoaded('quotes')) {
            /** @var EloquentCollection<int, PurchaseRfqQuote> $rfqQuotes */
            $rfqQuotes = $rfq->quotes;
            $quotePayloads = $rfqQuotes
                ->map(fn (PurchaseRfqQuote $quote): array => $this->quotePayload($quote))
                ->values()
                ->all();
        }

        $quotesBySupplier = collect($quotePayloads)->groupBy('purchase_rfq_supplier_id');
        $suppliers = [];

        if ($rfq->relationLoaded('suppliers')) {
            /** @var EloquentCollection<int, PurchaseRfqSupplier> $rfqSuppliers */
            $rfqSuppliers = $rfq->suppliers;
            $suppliers = $rfqSuppliers
                ->map(fn (PurchaseRfqSupplier $supplier): array => [
                    'id' => $supplier->id,
                    'purchase_rfq_id' => $supplier->purchase_rfq_id,
                    'supplier_id' => $supplier->supplier_id,
                    'supplier' => $supplier->supplier !== null ? [
                        'id' => $supplier->supplier->id,
                        'ulid' => $supplier->supplier->ulid,
                        'name' => $supplier->supplier->name,
                        'email' => $supplier->supplier->email,
                    ] : null,
                    'invited_at' => $supplier->invited_at?->toIso8601String(),
                    'responded_at' => $supplier->responded_at?->toIso8601String(),
                    'status' => $supplier->status,
                    'notes' => $supplier->notes,
                    'quotes' => $quotesBySupplier->get($supplier->id, collect())->values()->all(),
                    'created_at' => $supplier->created_at?->toIso8601String(),
                    'updated_at' => $supplier->updated_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        return [
            'id' => $rfq->id,
            'ulid' => $rfq->ulid,
            'company_id' => $rfq->company_id,
            'branch_id' => $rfq->branch_id,
            'branch' => $rfq->branch_id !== null ? [
                'id' => $rfq->branch_id,
                'ulid' => $branch?->ulid,
                'name' => $branch?->name,
            ] : null,
            'purchase_request_id' => $rfq->purchase_request_id,
            'purchase_request' => $rfq->purchase_request_id !== null ? [
                'id' => $rfq->purchase_request_id,
                'ulid' => $purchaseRequest?->ulid,
                'pr_number' => $purchaseRequest?->pr_number,
                'status' => $purchaseRequest?->status,
            ] : null,
            'number' => $rfq->number,
            'title' => $rfq->title,
            'currency_code' => $rfq->currency_code,
            'due_date' => $rfq->due_date->toDateString(),
            'status' => $rfq->status,
            'awarded_supplier_id' => $rfq->awarded_supplier_id,
            'awarded_supplier' => $rfq->awarded_supplier_id !== null ? [
                'id' => $rfq->awarded_supplier_id,
                'ulid' => $awardedSupplier?->ulid,
                'name' => $awardedSupplier?->name,
            ] : null,
            'awarded_purchase_order_id' => $rfq->awarded_purchase_order_id,
            'awarded_purchase_order' => $rfq->awarded_purchase_order_id !== null ? [
                'id' => $rfq->awarded_purchase_order_id,
                'ulid' => $awardedPurchaseOrder?->ulid,
                'po_number' => $awardedPurchaseOrder?->po_number,
                'status' => $awardedPurchaseOrder?->status,
            ] : null,
            'notes' => $rfq->notes,
            'created_by' => $rfq->created_by,
            'updated_by' => $rfq->updated_by,
            'creator' => $rfq->created_by !== null ? [
                'id' => $rfq->created_by,
                'name' => $creator?->name,
            ] : null,
            'updater' => $rfq->updated_by !== null ? [
                'id' => $rfq->updated_by,
                'name' => $updater?->name,
            ] : null,
            'sent_at' => $rfq->sent_at?->toIso8601String(),
            'awarded_at' => $rfq->awarded_at?->toIso8601String(),
            'cancelled_at' => $rfq->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $rfq->cancellation_reason,
            'items_count' => $rfq->getAttribute('items_count') !== null ? (int) $rfq->getAttribute('items_count') : null,
            'suppliers_count' => $rfq->getAttribute('suppliers_count') !== null ? (int) $rfq->getAttribute('suppliers_count') : null,
            'quotes_count' => $rfq->getAttribute('quotes_count') !== null ? (int) $rfq->getAttribute('quotes_count') : null,
            'items' => $items,
            'suppliers' => $suppliers,
            'quotes' => $quotePayloads,
            'created_at' => $rfq->created_at?->toIso8601String(),
            'updated_at' => $rfq->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quotePayload(PurchaseRfqQuote $quote): array
    {
        return [
            'id' => $quote->id,
            'purchase_rfq_id' => $quote->purchase_rfq_id,
            'purchase_rfq_supplier_id' => $quote->purchase_rfq_supplier_id,
            'purchase_rfq_item_id' => $quote->purchase_rfq_item_id,
            'unit_price' => (string) $quote->unit_price,
            'lead_time_days' => $quote->lead_time_days !== null ? (int) $quote->lead_time_days : null,
            'validity_date' => $quote->validity_date?->toDateString(),
            'notes' => $quote->notes,
            'is_selected' => (bool) $quote->is_selected,
            'created_at' => $quote->created_at?->toIso8601String(),
            'updated_at' => $quote->updated_at?->toIso8601String(),
        ];
    }
}

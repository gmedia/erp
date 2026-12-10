<?php

namespace App\Http\Resources\Portal\Vendor;

use App\Models\PurchaseOrder;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property SupplierBill $resource
 */
class VendorPortalBillResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PurchaseOrder|null $purchaseOrder */
        $purchaseOrder = $this->resource->purchaseOrder;
        $items = [];

        if ($this->resource->relationLoaded('items')) {
            $items = $this->resource->items
                ->map(static fn (SupplierBillItem $item): array => [
                    'id' => $item->id,
                    'purchase_order_item_id' => $item->purchase_order_item_id,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product?->name,
                    'description' => $item->description,
                    'quantity' => (string) $item->quantity,
                    'unit_price' => (string) $item->unit_price,
                    'discount_percent' => (string) $item->discount_percent,
                    'tax_percent' => (string) $item->tax_percent,
                    'line_total' => (string) $item->line_total,
                    'notes' => $item->notes,
                ])
                ->values()
                ->all();
        }

        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'bill_number' => $this->resource->bill_number,
            'purchase_order' => $this->resource->purchase_order_id === null ? null : [
                'id' => $this->resource->purchase_order_id,
                'ulid' => $purchaseOrder?->ulid,
                'po_number' => $purchaseOrder?->po_number,
            ],
            'supplier_invoice_number' => $this->resource->supplier_invoice_number,
            'supplier_invoice_date' => $this->resource->supplier_invoice_date?->toDateString(),
            'bill_date' => $this->resource->bill_date->toDateString(),
            'due_date' => $this->resource->due_date->toDateString(),
            'payment_terms' => $this->resource->payment_terms,
            'currency' => $this->resource->currency,
            'subtotal' => (string) $this->resource->subtotal,
            'tax_amount' => (string) $this->resource->tax_amount,
            'discount_amount' => (string) $this->resource->discount_amount,
            'grand_total' => (string) $this->resource->grand_total,
            'amount_paid' => (string) $this->resource->amount_paid,
            'withholding_tax_amount' => (string) $this->resource->withholding_tax_amount,
            'amount_due' => (string) $this->resource->amount_due,
            'status' => $this->resource->status,
            'notes' => $this->resource->notes,
            'submitted_via_portal' => $this->resource->portal_account_id !== null,
            'attachment_original_name' => $this->resource->attachment_original_name,
            'items' => $items,
        ];
    }
}

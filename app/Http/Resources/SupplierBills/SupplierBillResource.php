<?php

namespace App\Http\Resources\SupplierBills;

use App\Http\Resources\Concerns\BuildsAuditStampResourceData;
use App\Models\Branch;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property SupplierBill $resource
 */
class SupplierBillResource extends JsonResource
{
    use BuildsAuditStampResourceData;

    public function toArray($request): array
    {
        /** @var Supplier|null $supplier */
        $supplier = $this->resource->supplier;
        /** @var Branch|null $branch */
        $branch = $this->resource->branch;
        /** @var Department|null $department */
        $department = $this->resource->department;
        /** @var FiscalYear|null $fiscalYear */
        $fiscalYear = $this->resource->fiscalYear;
        /** @var PurchaseOrder|null $purchaseOrder */
        $purchaseOrder = $this->resource->purchaseOrder;
        /** @var GoodsReceipt|null $goodsReceipt */
        $goodsReceipt = $this->resource->goodsReceipt;

        $items = [];

        if ($this->resource->relationLoaded('items')) {
            /** @var EloquentCollection<int, SupplierBillItem> $billItems */
            $billItems = $this->resource->items;

            $items = $billItems
                ->map(fn (SupplierBillItem $item) => [
                    'id' => $item->id,
                    'purchase_order_item_id' => $item->purchase_order_item_id,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product?->name,
                    'account_id' => $item->account_id,
                    'account_name' => $item->account->name,
                    'description' => $item->description,
                    'quantity' => (string) $item->quantity,
                    'unit_price' => (string) $item->unit_price,
                    'discount_percent' => (string) $item->discount_percent,
                    'tax_percent' => (string) $item->tax_percent,
                    'tax_rule_id' => $item->tax_rule_id,
                    'tax_rule' => $item->relationLoaded('taxRule') && $item->taxRule !== null ? [
                        'id' => $item->taxRule->id,
                        'code' => $item->taxRule->code,
                        'name' => $item->taxRule->name,
                        'rate_percent' => (string) $item->taxRule->rate_percent,
                        'dpp_multiplier' => (string) $item->taxRule->dpp_multiplier,
                        'tax_type' => $item->taxRule->tax_type,
                        'is_inclusive' => (bool) $item->taxRule->is_inclusive,
                        'is_creditable' => (bool) $item->taxRule->is_creditable,
                    ] : null,
                    'dpp_multiplier_snapshot' => $item->dpp_multiplier_snapshot === null ? null : (string) $item->dpp_multiplier_snapshot,
                    'dpp_amount' => $item->dpp_amount === null ? null : (string) $item->dpp_amount,
                    'tax_amount' => $item->tax_amount === null ? null : (string) $item->tax_amount,
                    'line_total' => (string) $item->line_total,
                    'goods_receipt_item_id' => $item->goods_receipt_item_id,
                    'project_id' => $item->project_id,
                    'project_task_id' => $item->project_task_id,
                    'notes' => $item->notes,
                ])
                ->values()
                ->all();
        }

        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'bill_number' => $this->resource->bill_number,
            'supplier' => [
                'id' => $this->resource->supplier_id,
                'name' => $supplier?->name,
            ],
            'branch' => [
                'id' => $this->resource->branch_id,
                'name' => $branch?->name,
            ],
            'department' => [
                'id' => $this->resource->department_id,
                'name' => $department?->name,
            ],
            'fiscal_year' => [
                'id' => $this->resource->fiscal_year_id,
                'name' => $fiscalYear?->name,
            ],
            'purchase_order' => $this->resource->purchase_order_id ? [
                'id' => $this->resource->purchase_order_id,
                'ulid' => $purchaseOrder?->ulid,
                'po_number' => $purchaseOrder?->po_number,
            ] : null,
            'goods_receipt' => $this->resource->goods_receipt_id ? [
                'id' => $this->resource->goods_receipt_id,
                'gr_number' => $goodsReceipt?->gr_number,
            ] : null,
            'supplier_invoice_number' => $this->resource->supplier_invoice_number,
            'supplier_invoice_date' => $this->resource->supplier_invoice_date?->toDateString(),
            'bill_date' => $this->resource->bill_date->toDateString(),
            'due_date' => $this->resource->due_date->toDateString(),
            'payment_terms' => $this->resource->payment_terms,
            'currency' => $this->resource->currency,
            'exchange_rate' => (string) $this->resource->exchange_rate,
            'base_subtotal' => $this->resource->base_subtotal === null ? null : (string) $this->resource->base_subtotal,
            'base_tax_amount' => $this->resource->base_tax_amount === null ? null : (string) $this->resource->base_tax_amount,
            'base_grand_total' => $this->resource->base_grand_total === null ? null : (string) $this->resource->base_grand_total,
            'subtotal' => (string) $this->resource->subtotal,
            'tax_amount' => (string) $this->resource->tax_amount,
            'discount_amount' => (string) $this->resource->discount_amount,
            'grand_total' => (string) $this->resource->grand_total,
            'amount_paid' => (string) $this->resource->amount_paid,
            'withholding_tax_amount' => (string) $this->resource->withholding_tax_amount,
            'amount_due' => (string) $this->resource->amount_due,
            'status' => $this->resource->status,
            'notes' => $this->resource->notes,
            'journal_entry_id' => $this->resource->journal_entry_id,
            ...$this->auditStampFields($this->resource),
            'items' => $items,
        ];
    }
}

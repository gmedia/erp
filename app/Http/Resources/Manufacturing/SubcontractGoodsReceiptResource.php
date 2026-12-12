<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Penerimaan barang jadi subkontrak (T6B-PR6, #1344). JSON memuat `id` + `ulid`; FK tetap id
 * numerik. Pemanggil WAJIB eager-load `subcontractOrder`, `warehouse`, dan `items.product.unit`.
 *
 * @property GoodsReceipt $resource
 *
 * @mixin GoodsReceipt
 */
class SubcontractGoodsReceiptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $receipt = $this->resource;
        $order = $receipt->subcontractOrder;

        return [
            'id' => $receipt->id,
            'ulid' => $receipt->ulid,
            'gr_number' => $receipt->gr_number,
            'status' => $receipt->status,
            'receipt_date' => $receipt->receipt_date->toDateString(),
            'warehouse_id' => $receipt->warehouse_id,
            'warehouse' => $receipt->warehouse->only(['id', 'name']),
            'subcontract_order_id' => $receipt->subcontract_order_id,
            'subcontract_order' => $order === null ? null : [
                'id' => $order->id,
                'ulid' => $order->ulid,
                'order_number' => $order->order_number,
                'status' => $order->status,
            ],
            'subcontract_conversion_cost' => (string) $receipt->subcontract_conversion_cost,
            'base_total_cost' => $receipt->base_total_cost === null ? null : (string) $receipt->base_total_cost,
            'journal_entry_id' => $receipt->journal_entry_id,
            'notes' => $receipt->notes,
            'items' => $receipt->relationLoaded('items')
                ? $receipt->items->map(static function (GoodsReceiptItem $item): array {
                    return [
                        'id' => $item->id,
                        'subcontract_order_item_id' => $item->subcontract_order_item_id,
                        'product_id' => $item->product_id,
                        'product' => $item->product->only(['id', 'code', 'name']),
                        'unit_id' => $item->unit_id,
                        'unit' => $item->unit->only(['id', 'name', 'symbol']),
                        'quantity_received' => (string) $item->quantity_received,
                        'quantity_accepted' => (string) $item->quantity_accepted,
                        'quantity_rejected' => (string) $item->quantity_rejected,
                        'unit_price' => (string) $item->unit_price,
                    ];
                })->values()->all()
                : [],
            'created_at' => $receipt->created_at?->toIso8601String(),
            'updated_at' => $receipt->updated_at?->toIso8601String(),
        ];
    }
}

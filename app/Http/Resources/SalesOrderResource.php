<?php

namespace App\Http\Resources;

use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Services\Inventory\SalesOrderShortageReader;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property SalesOrder $resource
 *
 * @mixin SalesOrder
 */
class SalesOrderResource extends JsonResource
{
    /**
     * Relasi yang wajib di-eager-load sebelum resource dibentuk (hindari N+1 pada daftar & detail).
     *
     * @var list<string>
     */
    public const RELATIONS = [
        'customer.category',
        'branch',
        'company',
        'department',
        'creator',
        'defaultWarehouse',
        'items.product',
        'items.unit',
        'items.taxGroup',
        'billingMilestones',
        'stockReservations',
    ];

    /**
     * `ulid` adalah kunci URL publik; `id` tetap dikirim untuk FK dan payload (Rule 10).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $order = $this->resource;

        return [
            'id' => $order->id,
            'ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'sales_quotation_id' => $order->sales_quotation_id,
            'customer' => $this->simple($order->customer->only(['id', 'name', 'category_id'])),
            'branch' => $this->simple($order->branch->only(['id', 'name'])),
            'company' => $this->simple($order->company?->only(['id', 'name'])),
            'default_warehouse' => $this->simple($order->defaultWarehouse?->only(['id', 'name'])),
            'department' => $this->simple($order->department?->only(['id', 'name'])),
            'creator' => $this->simple($order->creator?->only(['id', 'name'])),
            'order_date' => $order->order_date->toDateString(),
            'expected_delivery_date' => $order->expected_delivery_date?->toDateString(),
            'billing_mode' => $order->billing_mode,
            'currency' => $order->currency,
            'subtotal' => $order->subtotal,
            'discount_amount' => $order->discount_amount,
            'tax_amount' => $order->tax_amount,
            'grand_total' => $order->grand_total,
            'billed_amount' => $order->billed_amount,
            'status' => $order->status,
            'credit_override_approved' => (bool) $order->credit_override_approved,
            'payment_terms' => $order->payment_terms,
            'notes' => $order->notes,
            'confirmed_at' => $order->confirmed_at?->toIso8601String(),
            'items' => $order->relationLoaded('items')
                ? $order->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'warehouse_id' => $item->warehouse_id,
                    'item_type' => $item->item_type,
                    'unit_id' => $item->unit_id,
                    'conversion_factor' => $item->conversionFactor(),
                    'account_id' => $item->account_id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'delivered_quantity' => $item->delivered_quantity,
                    'returned_quantity' => $item->returned_quantity,
                    'billed_quantity' => $item->billed_quantity,
                    'unit_price' => $item->unit_price,
                    'price_source' => $item->price_source,
                    'discount_percent' => $item->discount_percent,
                    'tax_group_id' => $item->tax_group_id,
                    'tax_rule_id' => $item->tax_rule_id,
                    'tax_percent' => $item->tax_percent,
                    'is_tax_inclusive' => $item->is_tax_inclusive,
                    'tax_amount' => $item->tax_amount,
                    'line_total' => $item->line_total,
                    'sort_order' => $item->sort_order,
                    'product' => $this->simple($item->product?->only(['id', 'name'])),
                    'unit' => $this->simple($item->unit?->only(['id', 'name'])),
                    'unit_label' => $item->unit?->name,
                    'tax_group' => $this->simple($item->taxGroup?->only(['id', 'ulid', 'code', 'name'])),
                    ...$this->shortage($order, $item),
                ])->values()->all()
                : null,
            'billing_milestones' => $order->relationLoaded('billingMilestones')
                ? $order->billingMilestones->map(fn ($milestone): array => [
                    'id' => $milestone->id,
                    'ulid' => $milestone->ulid,
                    'sequence' => $milestone->sequence,
                    'name' => $milestone->name,
                    'percentage' => $milestone->percentage,
                    'amount' => $milestone->amount,
                    'due_condition' => $milestone->due_condition,
                    'status' => $milestone->status,
                    'customer_invoice_id' => $milestone->customer_invoice_id,
                ])->values()->all()
                : null,
            'stock_reservations_count' => $order->relationLoaded('stockReservations')
                ? $order->stockReservations->count()
                : null,
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Kekurangan stok baris (#2261): `shortage_quantity` dalam satuan dokumen, `shortage_stock_quantity` dalam satuan stok.
     * Null bila reservasinya tidak dimuat.
     *
     * @return array{shortage_quantity: string|null, shortage_stock_quantity: string|null}
     */
    private function shortage(SalesOrder $order, SalesOrderItem $item): array
    {
        if (! $order->relationLoaded('stockReservations')) {
            return ['shortage_quantity' => null, 'shortage_stock_quantity' => null];
        }

        $reader = app(SalesOrderShortageReader::class);
        $shortage = $reader->forItem($order->status, $item, $order->stockReservations->where('sales_order_item_id', $item->id), $order->default_warehouse_id);

        return [
            'shortage_quantity' => $reader->inDocumentUnit($item, $shortage),
            'shortage_stock_quantity' => $shortage,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $value
     * @return array<string, mixed>|null
     */
    private function simple(?array $value): ?array
    {
        return $value === null || $value === [] ? null : $value;
    }
}

<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\SubcontractOrder;
use App\Models\SubcontractOrderItem;
use App\Support\Accounting\BcMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pesanan subkontrak (T6B-PR5, #1343). Pemanggil WAJIB eager-load
 * {@see SubcontractOrder::RESOURCE_RELATIONS}. JSON memuat `id` + `ulid`; FK tetap id numerik.
 *
 * Semua total kuantitas memakai BCMath (tanpa float); pembagian persentase aman saat total nol.
 *
 * @property SubcontractOrder $resource
 *
 * @mixin SubcontractOrder
 */
class SubcontractOrderResource extends JsonResource
{
    private static function decimal(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : '0.0000';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $order = $this->resource;
        $totalSent = '0';
        $totalReturned = '0';
        $totalScrap = '0';

        $items = $order->items->map(function (SubcontractOrderItem $item) use (&$totalSent, &$totalReturned, &$totalScrap): array {
            $sent = self::decimal($item->quantity_sent);
            $returned = self::decimal($item->quantity_returned);
            $scrap = self::decimal($item->quantity_scrap);

            $totalSent = bcadd($totalSent, $sent, 4);
            $totalReturned = bcadd($totalReturned, $returned, 4);
            $totalScrap = bcadd($totalScrap, $scrap, 4);

            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product' => $item->product->only(['id', 'code', 'name', 'tracking_mode']),
                'unit' => $item->product->unit->only(['id', 'name', 'symbol']),
                'quantity_sent' => $sent,
                'quantity_returned' => $returned,
                'quantity_scrap' => $scrap,
                'quantity_remaining' => $item->quantityRemaining(),
                'unit_cost' => self::decimal($item->unit_cost),
                'notes' => $item->notes,
            ];
        })->values()->all();

        $totalRemaining = bcsub(bcsub($totalSent, $totalReturned, 4), $totalScrap, 4);
        $returnedPercentage = bccomp($totalSent, '0', 4) === 0
            ? '0.00'
            : BcMath::round(bcmul(bcdiv(bcadd($totalReturned, $totalScrap, 4), $totalSent, 6), '100', 6), 2);

        return [
            'id' => $order->id,
            'ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'company_id' => $order->company_id,
            'company' => $order->company->only(['id', 'name']),
            'branch_id' => $order->branch_id,
            'branch' => $order->branch?->only(['id', 'name']),
            'supplier_id' => $order->supplier_id,
            'supplier' => $order->supplier->only(['id', 'name', 'email']),
            'bill_of_material_id' => $order->bill_of_material_id,
            'bill_of_material' => $order->billOfMaterial === null ? null : [
                'id' => $order->billOfMaterial->id,
                'finished_product' => $order->billOfMaterial->finishedProduct->only(['id', 'code', 'name']),
                'raw_material' => $order->billOfMaterial->rawMaterial->only(['id', 'code', 'name']),
                'quantity' => self::decimal($order->billOfMaterial->quantity),
            ],
            'production_order_id' => $order->production_order_id,
            'production_order' => $order->productionOrder === null ? null : [
                'id' => $order->productionOrder->id,
                'ulid' => $order->productionOrder->ulid,
                'order_number' => $order->productionOrder->order_number,
                'status' => $order->productionOrder->status,
            ],
            'issued_at' => $order->issued_at?->toIso8601String(),
            'due_date' => $order->due_date?->toDateString(),
            'notes' => $order->notes,
            'items' => $items,
            'totals' => [
                'quantity_sent' => $totalSent,
                'quantity_returned' => $totalReturned,
                'quantity_scrap' => $totalScrap,
                'quantity_remaining' => BcMath::round($totalRemaining, 4),
                'returned_percentage' => $returnedPercentage,
            ],
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }
}

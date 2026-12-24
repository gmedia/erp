<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InteractsWithCustomerPortal;
use App\Models\DeliveryOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pelacakan pesanan penjualan + pengiriman pelanggan portal (T5B-PR2, #1293).
 *
 * Draf dan pesanan menunggu persetujuan adalah dokumen internal dan tidak pernah tampil. Semua
 * kueri — termasuk surat jalan — dikunci ke `(company_id, customer_id)` akun portal.
 */
class CustomerPortalOrderController extends Controller
{
    use InteractsWithCustomerPortal;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->portalCompanyId($request);
        $customerId = $this->portalCustomerId($request);
        $status = $request->query('status');
        $search = $request->query('search');

        $orders = SalesOrder::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->whereNotIn('status', [SalesOrder::STATUS_DRAFT, SalesOrder::STATUS_PENDING_APPROVAL])
            ->when(
                is_string($status) && trim($status) !== '',
                fn (Builder $query) => $query->where('status', $status),
            )
            ->when(
                is_string($search) && trim($search) !== '',
                fn (Builder $query) => $query->where('order_number', 'like', '%' . trim($search) . '%'),
            )
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        $deliveries = $this->deliveriesFor($companyId, $customerId, $orders->getCollection()->pluck('id')->all());

        return response()->json([
            ...$orders->toArray(),
            'data' => $orders->getCollection()
                ->map(fn (SalesOrder $order): array => $this->serializeOrder($order, $deliveries[$order->id] ?? []))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, string $salesOrderUlid): JsonResponse
    {
        $order = $this->resolvePortalSalesOrder($request, $salesOrderUlid);
        $order->load(['items.product:id,name,code', 'items.unit:id,name']);

        $deliveries = $this->deliveriesFor(
            $this->portalCompanyId($request),
            $this->portalCustomerId($request),
            [$order->id],
        )[$order->id] ?? [];

        return response()->json([
            'data' => [
                ...$this->serializeOrder($order, $deliveries),
                'notes' => $order->notes,
                'items' => $order->items
                    ->map(fn (SalesOrderItem $item): array => $this->serializeOrderItem($item))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    /**
     * @param  list<int>  $salesOrderIds
     * @return array<int, list<DeliveryOrder>>
     */
    private function deliveriesFor(int $companyId, int $customerId, array $salesOrderIds): array
    {
        if ($salesOrderIds === []) {
            return [];
        }

        $grouped = [];

        foreach (DeliveryOrder::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->whereIn('sales_order_id', $salesOrderIds)
            ->whereIn('status', [DeliveryOrder::STATUS_DISPATCHED, DeliveryOrder::STATUS_DELIVERED])
            ->orderBy('delivery_date')
            ->orderBy('id')
            ->get() as $delivery) {
            $grouped[(int) $delivery->sales_order_id][] = $delivery;
        }

        return $grouped;
    }

    /**
     * @param  list<DeliveryOrder>  $deliveries
     * @return array<string, mixed>
     */
    private function serializeOrder(SalesOrder $order, array $deliveries): array
    {
        // Pesanan `completed` bisa bernilai tagih di bawah totalnya bila sebagian barang diretur sebelum ditagih.
        $unbilled = in_array($order->status, [SalesOrder::STATUS_CANCELLED, SalesOrder::STATUS_COMPLETED], true)
            ? '0.00'
            : bcsub($this->decimal($order->grand_total), $this->decimal($order->billed_amount), 2);

        return [
            'id' => $order->id,
            'ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'order_date' => $order->order_date->toDateString(),
            'expected_delivery_date' => $order->expected_delivery_date?->toDateString(),
            'status' => $order->status,
            'billing_mode' => $order->billing_mode,
            'currency' => $order->currency,
            'exchange_rate' => $this->money($order->exchange_rate),
            'subtotal' => $this->money($order->subtotal),
            'discount_amount' => $this->money($order->discount_amount),
            'tax_amount' => $this->money($order->tax_amount),
            'grand_total' => $this->money($order->grand_total),
            'billed_amount' => $this->money($order->billed_amount),
            'unbilled_amount' => bccomp($unbilled, '0.00', 2) > 0 ? $unbilled : '0.00',
            'deliveries' => array_map(
                fn (DeliveryOrder $delivery): array => $this->serializeDelivery($delivery),
                $deliveries,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeOrderItem(SalesOrderItem $item): array
    {
        return [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'product_name' => $item->product?->name,
            'description' => $item->description,
            'quantity' => $this->money($item->quantity),
            'delivered_quantity' => $this->money($item->delivered_quantity),
            'billed_quantity' => $this->money($item->billed_quantity),
            'unit_name' => $item->unit?->name,
            'unit_price' => $this->money($item->unit_price),
            'discount_percent' => $this->money($item->discount_percent),
            'tax_percent' => $this->money($item->tax_percent),
            'tax_amount' => $this->money($item->tax_amount),
            'line_total' => $this->money($item->line_total),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDelivery(DeliveryOrder $delivery): array
    {
        return [
            'id' => $delivery->id,
            'ulid' => $delivery->ulid,
            'delivery_number' => $delivery->delivery_number,
            'status' => $delivery->status,
            'delivery_date' => $delivery->delivery_date->toDateString(),
            'shipped_at' => $delivery->dispatched_at?->toIso8601String(),
            'delivered_at' => $delivery->status === DeliveryOrder::STATUS_DELIVERED
                ? $delivery->delivery_date->toDateString()
                : null,
            'tracking_number' => $delivery->tracking_number,
            'shipping_address' => $delivery->shipping_address,
        ];
    }
}

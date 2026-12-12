<?php

namespace App\Actions\DeliveryOrders;

use App\Exceptions\ApiErrorException;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Services\Wms\BinAllocationService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Simpan (buat / ubah) surat jalan berstatus `draft` (T1B-PR7).
 *
 * Aturan:
 * - SO harus `confirmed` atau `partially_delivered`.
 * - Hanya baris `stockable` yang boleh masuk DO (`service`/`non_stock` ditolak 422).
 * - Total `quantity_delivered` (termasuk DO non-cancelled lain) <= `sales_order_item.quantity`.
 * - Tahun fiskal tanggal pengiriman harus ada dan terbuka.
 */
class SaveDeliveryOrderDraftAction
{
    private const ALLOWED_SO_STATUSES = [
        SalesOrder::STATUS_CONFIRMED,
        SalesOrder::STATUS_PARTIALLY_DELIVERED,
    ];

    public function __construct(
        private readonly GenerateDeliveryOrderNumberAction $numbers,
        private readonly BinAllocationService $bins,
    ) {}

    /**
     * @param  array<string, mixed>  $header
     * @param  list<array{sales_order_item_id:int, quantity_delivered:string|int|float, unit_id?:int|null, warehouse_bin_id?:int|null, auto_allocate_bin?:bool, notes?:string|null}>  $items
     */
    public function create(SalesOrder $salesOrder, array $header, array $items, ?int $createdBy): DeliveryOrder
    {
        return TransactionRetrier::run(function () use ($salesOrder, $header, $items, $createdBy): DeliveryOrder {
            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($salesOrder->getKey())->lockForUpdate()->firstOrFail();

            $this->assertSalesOrderOpen($order);

            $deliveryDate = Carbon::parse((string) $header['delivery_date']);
            $fiscalYearId = $this->fiscalYearIdFor($deliveryDate);

            $delivery = DeliveryOrder::query()->create([
                'delivery_number' => $this->numbers->execute($order->branch_id, $deliveryDate, $order->company_id),
                'sales_order_id' => $order->id,
                'customer_id' => $order->customer_id,
                'branch_id' => $order->branch_id,
                'warehouse_id' => (int) $header['warehouse_id'],
                'company_id' => $order->company_id,
                'fiscal_year_id' => $fiscalYearId,
                'delivery_date' => $deliveryDate->toDateString(),
                'shipping_address' => $header['shipping_address'] ?? null,
                'driver_name' => $header['driver_name'] ?? null,
                'vehicle_number' => $header['vehicle_number'] ?? null,
                'tracking_number' => $header['tracking_number'] ?? null,
                'notes' => $header['notes'] ?? null,
                'status' => DeliveryOrder::STATUS_DRAFT,
                'created_by' => $createdBy,
            ]);

            $this->syncItems($delivery, $order, $items);

            return $delivery->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  list<array{sales_order_item_id:int, quantity_delivered:string|int|float, unit_id?:int|null, warehouse_bin_id?:int|null, auto_allocate_bin?:bool, notes?:string|null}>|null  $items
     */
    public function update(DeliveryOrder $deliveryOrder, array $header, ?array $items): DeliveryOrder
    {
        return TransactionRetrier::run(function () use ($deliveryOrder, $header, $items): DeliveryOrder {
            /** @var DeliveryOrder $locked */
            $locked = DeliveryOrder::query()->whereKey($deliveryOrder->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== DeliveryOrder::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => [__('delivery_orders.only_draft_editable')],
                ]);
            }

            $this->assertNotLockedByActivePickWave($locked, $header, $items);

            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($locked->sales_order_id)->lockForUpdate()->firstOrFail();
            $this->assertSalesOrderOpen($order);

            $deliveryDate = isset($header['delivery_date'])
                ? Carbon::parse((string) $header['delivery_date'])
                : Carbon::parse($locked->delivery_date);

            // Kolom header nullable: kunci yang DIKIRIM (termasuk null) menimpa nilai lama, agar
            // partial PUT bisa mengosongkan field (selaras SalesQuotationController).
            $nullableHeaders = ['shipping_address', 'driver_name', 'vehicle_number', 'tracking_number', 'notes'];
            $headerUpdates = [];
            foreach ($nullableHeaders as $column) {
                if (array_key_exists($column, $header)) {
                    $headerUpdates[$column] = $header[$column];
                }
            }

            $locked->forceFill(array_merge([
                'warehouse_id' => isset($header['warehouse_id']) ? (int) $header['warehouse_id'] : $locked->warehouse_id,
                'delivery_date' => $deliveryDate->toDateString(),
                'fiscal_year_id' => $this->fiscalYearIdFor($deliveryDate),
            ], $headerUpdates))->save();

            if ($items !== null) {
                $locked->items()->delete();
                $this->syncItems($locked, $order, $items);
            }

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    private function assertSalesOrderOpen(SalesOrder $order): void
    {
        if (! in_array($order->status, self::ALLOWED_SO_STATUSES, true)) {
            throw ValidationException::withMessages([
                'sales_order_id' => [__('delivery_orders.sales_order_not_deliverable')],
            ])->status(422);
        }
    }

    /**
     * DO yang pernah direferensikan tugas picking tidak boleh diubah gudangnya atau dibuatkan ulang
     * barisnya; baris task tetap memakai `delivery_order_id`/`delivery_order_item_id` (FK RESTRICT)
     * sehingga mengganti baris akan menghasilkan HTTP 500, termasuk wave completed/cancelled.
     */
    private function assertNotLockedByActivePickWave(DeliveryOrder $delivery, array $header, ?array $items): void
    {
        $warehouseChanged = isset($header['warehouse_id'])
            && (int) $header['warehouse_id'] !== (int) $delivery->warehouse_id;

        if (! $warehouseChanged && $items === null) {
            return;
        }

        $inUse = WarehousePickTask::query()
            ->where('delivery_order_id', $delivery->id)
            ->exists()
            || WarehousePickTaskAllocation::query()
                ->where('delivery_order_id', $delivery->id)
                ->exists();

        if ($inUse) {
            throw ApiErrorException::translated(422, 'wms.pick_wave_in_use', 'wms_api.pick_wave_in_use');
        }
    }

    private function fiscalYearIdFor(Carbon $date): int
    {
        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->first();

        if ($fiscalYear === null || ! $fiscalYear->isOpen()) {
            throw ValidationException::withMessages([
                'delivery_date' => [__('delivery_orders.fiscal_year_not_open')],
            ])->status(422);
        }

        return (int) $fiscalYear->id;
    }

    /**
     * @param  list<array{sales_order_item_id:int, quantity_delivered:string|int|float, unit_id?:int|null, warehouse_bin_id?:int|null, auto_allocate_bin?:bool, notes?:string|null}>  $items
     */
    private function syncItems(DeliveryOrder $delivery, SalesOrder $order, array $items): void
    {
        if ($items === []) {
            throw ValidationException::withMessages([
                'items' => [__('delivery_orders.items_required')],
            ])->status(422);
        }

        // Satu SO item hanya boleh muncul sekali per DO (defensif; FormRequest sudah `distinct`).
        $soItemIds = array_map(static fn (array $row): int => (int) $row['sales_order_item_id'], $items);
        if (count($soItemIds) !== count(array_unique($soItemIds))) {
            throw ValidationException::withMessages([
                'items' => [__('delivery_orders.over_delivery')],
            ])->status(422);
        }

        foreach ($items as $row) {
            // Item di luar SO ini -> 422 (bukan 404) agar tidak membocorkan keberadaan item lain.
            $soItem = SalesOrderItem::query()
                ->with('product')
                ->whereKey((int) $row['sales_order_item_id'])
                ->where('sales_order_id', $order->id)
                ->first();

            if ($soItem === null) {
                throw ValidationException::withMessages([
                    'items' => [__('delivery_orders.item_not_in_sales_order')],
                ])->status(422);
            }

            if (! $soItem->isStockable()) {
                throw ValidationException::withMessages([
                    'items' => [__('delivery_orders.item_not_stockable')],
                ])->status(422);
            }

            $quantity = (string) $row['quantity_delivered'];
            $alreadyDelivered = $this->deliveredQtyExcluding($soItem->id, $delivery->id);
            $remaining = bcsub((string) $soItem->quantity, $alreadyDelivered, 2);

            if (bccomp($quantity, '0', 2) <= 0 || bccomp($quantity, $remaining, 2) > 0) {
                throw ValidationException::withMessages([
                    'items' => [__('delivery_orders.over_delivery')],
                ])->status(422);
            }

            $product = $soItem->product;

            if (! $product instanceof Product) {
                throw ValidationException::withMessages([
                    'items' => [__('delivery_orders.item_not_stockable')],
                ])->status(422);
            }

            // T5C1-PR3: bin opsional/aditif; null = picking level gudang seperti sebelumnya.
            $binId = isset($row['warehouse_bin_id']) ? (int) $row['warehouse_bin_id'] : null;

            $warehouseBinId = $this->bins->resolvePickingBin(
                warehouseId: (int) $delivery->warehouse_id,
                companyId: $delivery->company_id !== null ? (int) $delivery->company_id : null,
                product: $product,
                quantity: $quantity,
                binId: $binId,
                autoAllocate: (bool) ($row['auto_allocate_bin'] ?? false),
            );

            DeliveryOrderItem::query()->create([
                'delivery_order_id' => $delivery->id,
                'sales_order_item_id' => $soItem->id,
                'product_id' => (int) $soItem->product_id,
                'unit_id' => $row['unit_id'] ?? $soItem->unit_id,
                'warehouse_bin_id' => $warehouseBinId,
                'quantity_ordered' => (string) $soItem->quantity,
                'quantity_delivered' => $quantity,
                'unit_cost' => 0,
                'cogs_amount' => 0,
                'notes' => $row['notes'] ?? null,
            ]);
        }
    }

    private function deliveredQtyExcluding(int $salesOrderItemId, ?int $exceptDeliveryId): string
    {
        $quantities = DeliveryOrderItem::query()
            ->where('sales_order_item_id', $salesOrderItemId)
            ->when($exceptDeliveryId !== null, fn ($q) => $q->where('delivery_order_id', '!=', $exceptDeliveryId))
            ->whereHas('deliveryOrder', fn ($query) => $query->where('status', '!=', DeliveryOrder::STATUS_CANCELLED))
            ->pluck('quantity_delivered');

        // BCMath murni (tanpa cast float) agar total kuantitas besar tidak kehilangan presisi.
        $sum = '0.00';

        foreach ($quantities as $quantity) {
            $text = is_scalar($quantity) ? trim((string) $quantity) : '';

            if ($text === '' || ! is_numeric($text)) {
                continue;
            }

            $sum = bcadd($sum, $text, 2);
        }

        return $sum;
    }
}

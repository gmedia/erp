<?php

namespace App\Actions\SalesReturns;

use App\Exceptions\ApiErrorException;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\FiscalYear;
use App\Models\SalesOrderItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Simpan (buat / ubah) retur penjualan berstatus `draft` (T1B-PR8). Retur `confirmed` diperlakukan
 * sama saat dihitung sebagai pengurang kuantitas yang masih bisa diretur (draft + confirmed).
 *
 * - Retur hanya dari surat jalan yang sudah dikirim (`dispatched`/`delivered`).
 * - Setiap baris merujuk baris DO; qty retur tidak boleh melebihi qty terkirim dikurangi retur
 *   draft + confirmed lain (pengecekan final ulang di ConfirmSalesReturnAction dengan kunci baris).
 * - Tahun fiskal tanggal retur harus terbuka.
 */
class SaveSalesReturnDraftAction
{
    private const RETURNABLE_DO_STATUSES = [
        DeliveryOrder::STATUS_DISPATCHED,
        DeliveryOrder::STATUS_DELIVERED,
    ];

    public function __construct(
        private readonly GenerateSalesReturnNumberAction $numbers,
        private readonly SalesReturnQuantityGuard $quantityGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $header
     * @param  list<array{delivery_order_item_id:int, quantity:string|int|float, unit_price?:string|int|float|null, notes?:string|null}>  $items
     */
    public function create(DeliveryOrder $deliveryOrder, array $header, array $items, ?int $createdBy): SalesReturn
    {
        return TransactionRetrier::run(function () use ($deliveryOrder, $header, $items, $createdBy): SalesReturn {
            /** @var DeliveryOrder $order */
            $order = DeliveryOrder::query()->whereKey($deliveryOrder->getKey())->lockForUpdate()->firstOrFail();

            $this->assertReturnable($order);

            $returnDate = Carbon::parse((string) $header['return_date']);

            $return = SalesReturn::query()->create([
                'return_number' => $this->numbers->execute($order->branch_id, $returnDate, $order->company_id),
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'fiscal_year_id' => $this->fiscalYearIdFor($returnDate),
                'sales_order_id' => $order->sales_order_id,
                'delivery_order_id' => $order->id,
                'customer_id' => $order->customer_id,
                'warehouse_id' => $order->warehouse_id,
                'return_date' => $returnDate->toDateString(),
                'reason' => (string) $header['reason'],
                'status' => SalesReturn::STATUS_DRAFT,
                'notes' => $header['notes'] ?? null,
                'created_by' => $createdBy,
            ]);

            $this->syncItems($return, $order, $items);

            return $return->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  list<array{delivery_order_item_id:int, quantity:string|int|float, unit_price?:string|int|float|null, notes?:string|null}>|null  $items
     */
    public function update(SalesReturn $salesReturn, array $header, ?array $items): SalesReturn
    {
        return TransactionRetrier::run(function () use ($salesReturn, $header, $items): SalesReturn {
            /** @var SalesReturn $locked */
            $locked = SalesReturn::query()->whereKey($salesReturn->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== SalesReturn::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'sales_return.not_draft', 'sales_returns.only_draft_editable');
            }

            /** @var DeliveryOrder $order */
            $order = DeliveryOrder::query()->whereKey($locked->delivery_order_id)->lockForUpdate()->firstOrFail();
            $this->assertReturnable($order);

            $returnDate = isset($header['return_date'])
                ? Carbon::parse((string) $header['return_date'])
                : Carbon::parse($locked->return_date);

            $locked->forceFill([
                'return_date' => $returnDate->toDateString(),
                'fiscal_year_id' => $this->fiscalYearIdFor($returnDate),
                'reason' => $header['reason'] ?? $locked->reason,
                'notes' => array_key_exists('notes', $header) ? $header['notes'] : $locked->notes,
            ])->save();

            if ($items !== null) {
                $locked->items()->delete();
                $this->syncItems($locked, $order, $items);
            }

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    private function assertReturnable(DeliveryOrder $order): void
    {
        if (! in_array($order->status, self::RETURNABLE_DO_STATUSES, true)) {
            throw ApiErrorException::translated(422, 'sales_return.delivery_not_dispatched', 'sales_returns.delivery_not_dispatched');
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
                'return_date' => [__('sales_returns.fiscal_year_not_open')],
            ])->status(422);
        }

        return (int) $fiscalYear->id;
    }

    /**
     * @param  list<array{delivery_order_item_id:int, quantity:string|int|float, unit_price?:string|int|float|null, notes?:string|null}>  $items
     */
    private function syncItems(SalesReturn $return, DeliveryOrder $order, array $items): void
    {
        if ($items === []) {
            throw ValidationException::withMessages([
                'items' => [__('sales_returns.items_required')],
            ])->status(422);
        }

        $doItemIds = array_map(static fn (array $row): int => (int) $row['delivery_order_item_id'], $items);

        if (count($doItemIds) !== count(array_unique($doItemIds))) {
            throw ValidationException::withMessages([
                'items' => [__('sales_returns.over_return')],
            ])->status(422);
        }

        foreach ($items as $row) {
            // Baris DO di luar surat jalan ini -> 422 (bukan 404) agar tidak membocorkan item lain.
            $doItem = DeliveryOrderItem::query()
                ->whereKey((int) $row['delivery_order_item_id'])
                ->where('delivery_order_id', $order->id)
                ->first();

            if ($doItem === null) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_returns.item_not_in_delivery_order')],
                ])->status(422);
            }

            $quantity = (string) $row['quantity'];
            $this->quantityGuard->assertWithinReturnable($doItem, $quantity, excludeReturnId: $return->id);

            $salesOrderItem = SalesOrderItem::query()->find($doItem->sales_order_item_id);
            $salesOrderUnitPrice = $salesOrderItem !== null ? $salesOrderItem->unit_price : 0;

            $unitPrice = (string) ($row['unit_price'] ?? $salesOrderUnitPrice);
            $subtotal = round((float) $quantity * (float) $unitPrice, 2);

            SalesReturnItem::query()->create([
                'sales_return_id' => $return->id,
                'delivery_order_item_id' => $doItem->id,
                'sales_order_item_id' => $doItem->sales_order_item_id,
                'customer_invoice_item_id' => $this->customerInvoiceItemIdFor($doItem),
                'product_id' => $doItem->product_id,
                'unit_id' => $doItem->unit_id,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'unit_cost' => (string) $doItem->unit_cost,
                'cogs_amount' => round((float) $quantity * (float) $doItem->unit_cost, 2),
                'subtotal' => $subtotal,
                // Pajak dihitung saat konfirmasi (aturan pajak aktif pada tanggal retur); draf hanya nilai komersial.
                'tax_amount' => 0,
                'line_total' => $subtotal,
                'tax_group_id' => $salesOrderItem?->tax_group_id,
                'notes' => $row['notes'] ?? null,
            ]);
        }

        $this->refreshHeaderLinkage($return);
    }

    /**
     * Baris faktur penjualan (non-cancelled) yang memuat baris DO ini; fallback ke baris SO asal.
     * Nilai ini menentukan akun pendapatan CreditNoteItem dan `tax_percent` aktual saat konfirmasi.
     */
    private function customerInvoiceItemIdFor(DeliveryOrderItem $doItem): ?int
    {
        $query = CustomerInvoiceItem::query()
            ->join('customer_invoices', 'customer_invoices.id', '=', 'customer_invoice_items.customer_invoice_id')
            ->where('customer_invoices.status', '!=', 'cancelled')
            ->orderByDesc('customer_invoices.id')
            ->select('customer_invoice_items.id');

        $id = (clone $query)->where('customer_invoice_items.delivery_order_item_id', $doItem->id)->value('customer_invoice_items.id');

        // sales_order_item_id pada delivery_order_items NOT NULL (lihat migrasi delivery_orders).
        $id ??= (clone $query)->where('customer_invoice_items.sales_order_item_id', $doItem->sales_order_item_id)->value('customer_invoice_items.id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Tautkan retur ke faktur penjualan non-cancelled yang memuat SO/DO asal (sumber baris faktur & pajak).
     */
    private function refreshHeaderLinkage(SalesReturn $return): void
    {
        $customerInvoiceId = CustomerInvoice::query()
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) use ($return): void {
                $q->where('delivery_order_id', $return->delivery_order_id);
                if ($return->sales_order_id !== null) {
                    $q->orWhere('sales_order_id', $return->sales_order_id);
                }
            })
            ->orderByDesc('id')
            ->value('id');

        $return->forceFill([
            'customer_invoice_id' => $customerInvoiceId,
            'subtotal' => round((float) $return->items()->sum('subtotal'), 2),
            'tax_amount' => 0,
            'grand_total' => round((float) $return->items()->sum('line_total'), 2),
        ])->save();
    }
}

<?php

namespace App\Actions\PurchaseRfqs;

use App\Exceptions\ApiErrorException;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRfq;
use App\Models\PurchaseRfqItem;
use App\Models\PurchaseRfqQuote;
use App\Models\PurchaseRfqSupplier;
use App\Models\Warehouse;
use App\Services\Inventory\ProductUnitFactorResolver as UnitFactorResolver;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Collection;

/**
 * Tetapkan pemenang RFQ dan buat draft Purchase Order dari penawaran pemenang (#2300).
 */
class AwardPurchaseRfqAction
{
    public function __construct(
        private readonly UnitFactorResolver $unitFactors,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function execute(PurchaseRfq $purchaseRfq, array $payload, ?int $userId = null): PurchaseRfq
    {
        return TransactionRetrier::run(function () use ($purchaseRfq, $payload, $userId): PurchaseRfq {
            /** @var PurchaseRfq $locked */
            $locked = PurchaseRfq::query()->whereKey($purchaseRfq->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === PurchaseRfq::STATUS_AWARDED || $locked->awarded_purchase_order_id !== null) {
                throw ApiErrorException::translated(422, 'purchase_rfq.already_awarded', 'purchase_rfq.already_awarded');
            }

            if (! in_array($locked->status, [PurchaseRfq::STATUS_SENT, PurchaseRfq::STATUS_EVALUATING], true)) {
                throw ApiErrorException::translated(422, 'purchase_rfq.invalid_status', 'purchase_rfq.invalid_status');
            }

            $supplierPivot = $this->resolveWinner($locked, $payload);
            $selectedItems = $this->resolveSelectedItems($locked, $payload);

            /** @var Collection<int, PurchaseRfqQuote> $quotes */
            $quotes = PurchaseRfqQuote::query()
                ->where('purchase_rfq_supplier_id', $supplierPivot->id)
                ->whereIn('purchase_rfq_item_id', $selectedItems->pluck('id'))
                ->get()
                ->keyBy('purchase_rfq_item_id');

            foreach ($selectedItems as $item) {
                if (! $quotes->has($item->id)) {
                    throw ApiErrorException::translated(422, 'purchase_rfq.incomplete_quote', 'purchase_rfq.incomplete_quote');
                }

                if ($item->product_id === null || $item->unit_id === null) {
                    throw ApiErrorException::translated(422, 'purchase_rfq.item_incomplete', 'purchase_rfq.item_incomplete');
                }
            }

            $warehouse = $this->resolveWarehouse($locked, $payload);

            if ($locked->branch_id !== null
                && $warehouse->branch_id !== null
                && (int) $warehouse->branch_id !== (int) $locked->branch_id) {
                throw ApiErrorException::translated(
                    422,
                    'purchase_rfq.invalid_reference',
                    'purchase_rfq.invalid_reference',
                    ['attribute' => 'warehouse'],
                );
            }

            $factorItems = $selectedItems->map(function (PurchaseRfqItem $item) use ($quotes): array {
                /** @var PurchaseRfqQuote $quote */
                $quote = $quotes->get($item->id);

                return [
                    'product_id' => (int) $item->product_id,
                    'unit_id' => (int) $item->unit_id,
                    'unit_price' => (string) $quote->unit_price,
                ];
            })->values()->all();

            $factors = $this->unitFactors->forItems($factorItems);

            $subtotal = '0.00';
            $lines = [];

            foreach ($selectedItems->values() as $index => $item) {
                /** @var PurchaseRfqQuote $quote */
                $quote = $quotes->get($item->id);
                $quantity = (string) $item->quantity;
                $unitPrice = (string) $quote->unit_price;
                $lineTotal = BcMath::round(bcmul($quantity, $unitPrice, 8), 2);
                $subtotal = bcadd($subtotal, $lineTotal, 2);

                $lines[] = [
                    'purchase_request_item_id' => null,
                    'product_id' => (int) $item->product_id,
                    'unit_id' => (int) $item->unit_id,
                    'conversion_factor' => $factors[$index] ?? '1.0000',
                    'quantity' => $quantity,
                    'quantity_received' => '0.00',
                    'unit_price' => $unitPrice,
                    'discount_percent' => '0.00',
                    'tax_percent' => '0.00',
                    'line_total' => $lineTotal,
                    'notes' => $quote->notes ?? $item->notes,
                ];
            }

            $purchaseOrder = PurchaseOrder::query()->create([
                'company_id' => $locked->company_id,
                'po_number' => $this->generatePurchaseOrderNumber(),
                'supplier_id' => (int) $supplierPivot->supplier_id,
                'warehouse_id' => (int) $warehouse->id,
                'order_date' => (string) ($payload['order_date'] ?? now()->toDateString()),
                'expected_delivery_date' => $payload['expected_delivery_date'] ?? null,
                'payment_terms' => $payload['payment_terms'] ?? null,
                'currency' => $locked->currency_code,
                'subtotal' => $subtotal,
                'tax_amount' => '0.00',
                'discount_amount' => '0.00',
                'grand_total' => $subtotal,
                'status' => PurchaseOrder::STATUS_DRAFT,
                'notes' => $payload['notes'] ?? null,
                'shipping_address' => $payload['shipping_address'] ?? null,
                'created_by' => $userId,
            ]);

            foreach ($lines as $line) {
                $purchaseOrder->items()->create($line);
            }

            PurchaseRfqQuote::query()
                ->where('purchase_rfq_id', $locked->id)
                ->update(['is_selected' => false]);

            PurchaseRfqQuote::query()
                ->where('purchase_rfq_supplier_id', $supplierPivot->id)
                ->whereIn('purchase_rfq_item_id', $selectedItems->pluck('id'))
                ->update(['is_selected' => true]);

            $locked->update([
                'status' => PurchaseRfq::STATUS_AWARDED,
                'awarded_supplier_id' => (int) $supplierPivot->supplier_id,
                'awarded_purchase_order_id' => $purchaseOrder->id,
                'awarded_at' => now(),
                'updated_by' => $userId,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveWinner(PurchaseRfq $purchaseRfq, array $payload): PurchaseRfqSupplier
    {
        $query = $purchaseRfq->suppliers();

        if (($payload['purchase_rfq_supplier_id'] ?? null) !== null && $payload['purchase_rfq_supplier_id'] !== '') {
            $supplier = $query->whereKey((int) $payload['purchase_rfq_supplier_id'])->first();
        } elseif (($payload['supplier_id'] ?? null) !== null && $payload['supplier_id'] !== '') {
            $supplier = $query->where('supplier_id', (int) $payload['supplier_id'])->first();
        } else {
            $supplier = null;
        }

        if (! $supplier instanceof PurchaseRfqSupplier) {
            throw ApiErrorException::translated(
                422,
                'purchase_rfq.invalid_reference',
                'purchase_rfq.invalid_reference',
                ['attribute' => 'supplier'],
            );
        }

        return $supplier;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveWarehouse(PurchaseRfq $purchaseRfq, array $payload): Warehouse
    {
        $warehouseId = $payload['warehouse_id'] ?? null;

        if ($warehouseId !== null && $warehouseId !== '') {
            $warehouse = Warehouse::query()->whereKey((int) $warehouseId)->first();
        } else {
            $warehouse = Warehouse::query()
                ->when(
                    $purchaseRfq->branch_id !== null,
                    fn ($query) => $query->where('branch_id', $purchaseRfq->branch_id),
                )
                ->orderBy('id')
                ->first();
        }

        if (! $warehouse instanceof Warehouse) {
            throw ApiErrorException::translated(
                422,
                'purchase_rfq.invalid_reference',
                'purchase_rfq.invalid_reference',
                ['attribute' => 'warehouse'],
            );
        }

        return $warehouse;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Collection<int, PurchaseRfqItem>
     */
    private function resolveSelectedItems(PurchaseRfq $purchaseRfq, array $payload): Collection
    {
        /** @var Collection<int, PurchaseRfqItem> $items */
        $items = $purchaseRfq->items()->orderBy('id')->get();
        $itemIds = $payload['item_ids'] ?? $payload['selected_item_ids'] ?? null;

        if (! is_array($itemIds) || $itemIds === []) {
            if ($items->isEmpty()) {
                throw ApiErrorException::translated(
                    422,
                    'purchase_rfq.invalid_reference',
                    'purchase_rfq.invalid_reference',
                    ['attribute' => 'item'],
                );
            }

            return $items;
        }

        $requestedIds = array_values(array_unique(array_map('intval', $itemIds)));
        $selected = $items->whereIn('id', $requestedIds)->values();

        if ($selected->count() !== count($requestedIds)) {
            throw ApiErrorException::translated(
                422,
                'purchase_rfq.invalid_reference',
                'purchase_rfq.invalid_reference',
                ['attribute' => 'item'],
            );
        }

        return $selected;
    }

    private function generatePurchaseOrderNumber(): string
    {
        $prefix = 'PO-' . now()->format('Y') . '-';

        $lastSequence = PurchaseOrder::query()
            ->where('po_number', 'like', $prefix . '%')
            ->pluck('po_number')
            ->map(fn (mixed $value): int => (int) substr((string) $value, strlen($prefix)))
            ->max() ?? 0;

        return $prefix . str_pad((string) ($lastSequence + 1), 6, '0', STR_PAD_LEFT);
    }
}

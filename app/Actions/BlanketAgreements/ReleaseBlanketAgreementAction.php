<?php

namespace App\Actions\BlanketAgreements;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Models\BlanketPurchaseAgreement;
use App\Models\BlanketPurchaseAgreementItem;
use App\Models\BlanketPurchaseAgreementRelease;
use App\Models\PurchaseOrder;
use App\Models\Warehouse;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ReleaseBlanketAgreementAction
{
    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  sudah divalidasi (warehouse_id, release_date, notes, items)
     */
    public function execute(
        BlanketPurchaseAgreement $agreement,
        array $payload,
        int $companyId,
        ?int $userId,
    ): BlanketPurchaseAgreementRelease {
        return TransactionRetrier::run(function () use ($agreement, $payload, $companyId, $userId): BlanketPurchaseAgreementRelease {
            $locked = BlanketPurchaseAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== BlanketPurchaseAgreement::STATUS_ACTIVE) {
                throw ApiErrorException::translated(422, 'blanket_agreement.invalid_status', 'blanket_agreement.invalid_status');
            }

            $releaseDate = Carbon::createFromFormat('Y-m-d', (string) $payload['release_date'])->startOfDay();
            $releaseDateString = $releaseDate->toDateString();

            if ($releaseDateString < $locked->start_date->toDateString()
                || $releaseDateString > $locked->end_date->toDateString()) {
                throw ApiErrorException::translated(422, 'blanket_agreement.release_outside_period', 'blanket_agreement.release_outside_period');
            }

            /** @var Collection<int, BlanketPurchaseAgreementItem> $items */
            $items = BlanketPurchaseAgreementItem::query()
                ->where('blanket_purchase_agreement_id', $locked->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var array<int, array{item: BlanketPurchaseAgreementItem, qty: string, notes: string|null}> $lines */
            $lines = [];
            $payloadItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];

            foreach ($payloadItems as $line) {
                if (! is_array($line)) {
                    continue;
                }

                $item = $this->resolveItem($line, $items);
                $qty = $this->decimal($line['quantity'] ?? '0');

                if (bccomp($qty, '0', 4) <= 0) {
                    throw ApiErrorException::translated(422, 'blanket_agreement.invalid_quantity', 'blanket_agreement.invalid_quantity');
                }

                $itemId = (int) $item->id;

                if (! isset($lines[$itemId])) {
                    $lines[$itemId] = [
                        'item' => $item,
                        'qty' => '0.0000',
                        'notes' => isset($line['notes']) && is_string($line['notes']) ? $line['notes'] : null,
                    ];
                }

                $lines[$itemId]['qty'] = bcadd($lines[$itemId]['qty'], $qty, 4);

                if (isset($line['notes']) && is_string($line['notes'])) {
                    $lines[$itemId]['notes'] = $line['notes'];
                }
            }

            $totalRelease = '0.0000';

            foreach ($lines as $line) {
                $remaining = bcsub((string) $line['item']->contracted_qty, (string) $line['item']->released_qty, 4);

                if (bccomp($line['qty'], $remaining, 4) > 0) {
                    throw ApiErrorException::translated(422, 'blanket_agreement.release_exceeds_item_qty', 'blanket_agreement.release_exceeds_item_qty');
                }

                $lineAmount = $this->lineAmount($line['qty'], (string) $line['item']->agreed_unit_price);
                $totalRelease = bcadd($totalRelease, $lineAmount, 4);
            }

            if ($locked->max_amount !== null) {
                $remainingMax = bcsub((string) $locked->max_amount, (string) $locked->committed_amount, 4);

                if (bccomp($totalRelease, $remainingMax, 4) > 0) {
                    throw ApiErrorException::translated(422, 'blanket_agreement.release_exceeds_max_amount', 'blanket_agreement.release_exceeds_max_amount');
                }
            }

            $warehouseId = (int) $payload['warehouse_id'];
            $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'branch_id']);

            $poNumber = $this->numbers->execute(
                documentType: 'purchase_order',
                prefix: 'PO',
                branchId: $warehouse?->branch_id !== null ? (int) $warehouse->branch_id : $locked->branch_id,
                date: $releaseDate->copy(),
                companyId: $companyId,
                existingModel: PurchaseOrder::class,
                numberColumn: 'po_number',
            );

            $poLines = [];
            $subtotal = '0.00';

            foreach ($lines as $line) {
                $poQty = BcMath::round($line['qty'], 2);
                $poUnitPrice = BcMath::round((string) $line['item']->agreed_unit_price, 2);
                $lineTotal = BcMath::round(bcmul($poQty, $poUnitPrice, 8), 2);
                $subtotal = bcadd($subtotal, $lineTotal, 2);

                $poLines[] = [
                    'product_id' => (int) $line['item']->product_id,
                    'unit_id' => (int) $line['item']->unit_id,
                    'conversion_factor' => '1.0000',
                    'quantity' => $poQty,
                    'quantity_received' => 0,
                    'unit_price' => $poUnitPrice,
                    'discount_percent' => 0,
                    'tax_percent' => 0,
                    'line_total' => $lineTotal,
                    'notes' => $line['notes'] ?? null,
                ];
            }

            $purchaseOrder = PurchaseOrder::query()->create([
                'company_id' => $companyId,
                'po_number' => $poNumber,
                'supplier_id' => $locked->supplier_id,
                'warehouse_id' => $warehouseId,
                'order_date' => $releaseDateString,
                'expected_delivery_date' => null,
                'payment_terms' => null,
                'currency' => $locked->currency_code,
                'subtotal' => $subtotal,
                'tax_amount' => '0.00',
                'discount_amount' => '0.00',
                'grand_total' => $subtotal,
                'status' => PurchaseOrder::STATUS_DRAFT,
                'notes' => $payload['notes'] ?? null,
                'shipping_address' => null,
                'created_by' => $userId,
            ]);

            foreach ($poLines as $poLine) {
                $purchaseOrder->items()->create($poLine);
            }

            foreach ($lines as $line) {
                $item = $line['item'];
                $item->released_qty = bcadd((string) $item->released_qty, $line['qty'], 4);
                $item->save();
            }

            $newCommitted = bcadd((string) $locked->committed_amount, $totalRelease, 4);
            $allExhausted = $items->every(
                fn (BlanketPurchaseAgreementItem $item): bool => bccomp((string) $item->released_qty, (string) $item->contracted_qty, 4) >= 0,
            );
            $reachedMax = $locked->max_amount !== null
                && bccomp($newCommitted, (string) $locked->max_amount, 4) >= 0;

            $locked->committed_amount = $newCommitted;

            if ($allExhausted || $reachedMax) {
                $locked->status = BlanketPurchaseAgreement::STATUS_EXHAUSTED;
            }

            $locked->updated_by = $userId;
            $locked->save();

            $release = BlanketPurchaseAgreementRelease::query()->create([
                'company_id' => $companyId,
                'blanket_purchase_agreement_id' => $locked->id,
                'purchase_order_id' => $purchaseOrder->id,
                'released_amount' => $totalRelease,
                'released_at' => $releaseDate,
                'released_by' => $userId,
                'notes' => $payload['notes'] ?? null,
            ]);

            return $release->load('purchaseOrder');
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  Collection<int, BlanketPurchaseAgreementItem>  $items
     */
    private function resolveItem(array $line, Collection $items): BlanketPurchaseAgreementItem
    {
        $itemId = $line['blanket_purchase_agreement_item_id'] ?? null;

        if ($itemId !== null) {
            $item = $items->get((int) $itemId);

            if ($item instanceof BlanketPurchaseAgreementItem) {
                return $item;
            }

            throw ApiErrorException::translated(422, 'blanket_agreement.item_not_found', 'blanket_agreement.item_not_found');
        }

        $productId = (int) ($line['product_id'] ?? 0);
        $unitId = isset($line['unit_id']) ? (int) $line['unit_id'] : null;

        $matches = $items->filter(
            fn (BlanketPurchaseAgreementItem $item): bool => (int) $item->product_id === $productId
                && ($unitId === null || (int) $item->unit_id === $unitId),
        )->values();

        if ($matches->count() === 1 && $matches->first() instanceof BlanketPurchaseAgreementItem) {
            return $matches->first();
        }

        throw ApiErrorException::translated(422, 'blanket_agreement.item_not_found', 'blanket_agreement.item_not_found');
    }

    private function lineAmount(string $qty, string $unitPrice): string
    {
        $normalizedQty = $this->decimal($qty);
        $normalizedPrice = $this->decimal($unitPrice);

        return BcMath::round(bcmul($normalizedQty, $normalizedPrice, 8), 4);
    }

    private function decimal(mixed $value): string
    {
        return BcMath::round(BcMath::normalizeDecimalString($value) ?? '0', 4);
    }
}

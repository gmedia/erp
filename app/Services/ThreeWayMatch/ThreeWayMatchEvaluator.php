<?php

namespace App\Services\ThreeWayMatch;

use App\Models\Branch;
use App\Models\Company;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrderItem;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\SupplierBillMatchException;
use App\Models\SupplierReturnItem;
use App\Models\ThreeWayMatchPolicy;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Evaluator 3-way match PO-GR-Bill deterministik berbasis BCMath (T8A-PR1, #1635).
 *
 * - Seluruh aritmetika kuantitas/harga/selisih memakai BCMath skala 4 tanpa cast float.
 * - Tagihan non-PO mandiri dan baris saldo awal tidak wajib match (`not_required`).
 * - Baris PO stockable tanpa tautan GR dialokasikan FIFO ke GR confirmed yang belum ditagih
 *   (setelah dikurangi retur pemasok confirmed) agar posting tagihan membersihkan 21150 GR/IR.
 * - `cumulative_billed_qty` hanya menghitung tagihan posted/confirmed non-draft + tagihan ini.
 * - Selisih harga komersial (51000) dipisahkan dari selisih kurs PSAK 10.
 */
class ThreeWayMatchEvaluator
{
    public const STATUS_MATCHED = 'matched';

    public const STATUS_WITHIN_TOLERANCE = 'within_tolerance';

    public const STATUS_EXCEPTION_MISSING_GR = SupplierBillMatchException::CODE_MISSING_GR;

    public const STATUS_EXCEPTION_QTY = SupplierBillMatchException::CODE_QTY;

    public const STATUS_EXCEPTION_PRICE = SupplierBillMatchException::CODE_PRICE;

    public const STATUS_EXCEPTION_MISSING_PO_LINK = SupplierBillMatchException::CODE_MISSING_PO_LINK;

    /**
     * Status tagihan yang tidak dihitung sebagai billed pada cumulative_billed_qty.
     *
     * @var list<string>
     */
    private const EXCLUDED_BILL_STATUSES = ['draft', 'pending_match_approval', 'cancelled', 'void'];

    /**
     * Status tagihan lain yang tidak mengikat alokasi FIFO GR. Draft tetap dianggap sudah
     * menautkan GR agar dua draft tidak mengalokasikan baris GR confirmed yang sama.
     *
     * @var list<string>
     */
    private const UNALLOCATED_BILL_STATUSES = ['cancelled', 'void'];

    /**
     * @return array{bill_id: int, status: string, items: list<array<string, mixed>>, exceptions: int}
     */
    public function evaluateAndAllocate(SupplierBill $bill, bool $lockRows = true): array
    {
        return DB::transaction(function () use ($bill, $lockRows): array {
            $bill = SupplierBill::query()->findOrFail($bill->id);
            /** @var EloquentCollection<int, SupplierBillItem> $items */
            $items = $bill->items()->with('product')->orderBy('id')->get();
            $policy = $this->resolvePolicy($bill);
            $billIsPoLinked = $bill->purchase_order_id !== null;
            $standaloneNonPo = ! $billIsPoLinked && $items->every(
                static fn (SupplierBillItem $item): bool => $item->purchase_order_item_id === null
                    && $item->goods_receipt_item_id === null,
            );

            $directGrIds = $this->intIds($items->pluck('goods_receipt_item_id')->all());
            $poItemIds = $this->resolvePoItemIds($items, $directGrIds);

            // Kunci baris PO lebih dulu (id ASC), baru kandidat GR confirmed (id ASC) agar
            // dua evaluasi paralel tidak saling deadlock.
            if ($lockRows && $poItemIds !== []) {
                PurchaseOrderItem::query()
                    ->whereIn('id', $poItemIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            $grItems = $this->loadCandidateGrItems($poItemIds, $directGrIds, $lockRows);
            /** @var EloquentCollection<int, PurchaseOrderItem> $poItems */
            $poItems = $poItemIds === []
                ? new EloquentCollection
                : PurchaseOrderItem::query()
                    ->with('purchaseOrder')
                    ->whereIn('id', $poItemIds)
                    ->get()
                    ->keyBy('id');

            [$grItemsByPo, $grItemsById] = $this->groupGrItems($grItems);
            $allGrIds = $this->intIds($grItems->pluck('id')->all());
            $returnedByGr = $this->confirmedReturnQtyByGrItem($allGrIds);
            $otherBilledByGr = $this->otherBilledQtyByGrItem($bill, $allGrIds);
            $netReceivedByPo = $this->netReceivedQtyByPo($grItemsByPo, $returnedByGr);
            $cumulativeByPo = $this->cumulativeBilledQtyByPo($bill, $items, $poItemIds);
            $availableByGr = $this->availableQtyByGrItem($grItems, $items, $returnedByGr, $otherBilledByGr);

            $allocationsByItem = $this->allocateFifoLines(
                $items,
                $standaloneNonPo,
                $grItemsByPo,
                $availableByGr,
            );

            $lineResults = [];
            $exceptions = [];

            foreach ($items as $item) {
                $itemPoItemId = $this->resolveItemPoItemId($item, $grItemsById);

                $outcome = $this->evaluateItem(
                    bill: $bill,
                    item: $item,
                    policy: $policy,
                    billIsPoLinked: $billIsPoLinked,
                    standaloneNonPo: $standaloneNonPo,
                    poItem: $itemPoItemId !== null ? $poItems->get($itemPoItemId) : null,
                    grItem: $item->goods_receipt_item_id !== null ? $grItemsById->get((int) $item->goods_receipt_item_id) : null,
                    poItemId: $itemPoItemId,
                    hasConfirmedGr: $this->hasConfirmedGrForItem($item, $grItemsByPo, $grItemsById),
                    netReceivedByPo: $netReceivedByPo,
                    cumulativeByPo: $cumulativeByPo,
                    allocations: $allocationsByItem[(int) $item->id] ?? [],
                );

                $item->match_status = $outcome['status'];

                if ($item->isDirty()) {
                    $item->save();
                }

                foreach ($outcome['issues'] as $code) {
                    $exceptions[] = [
                        'supplier_bill_item_id' => (int) $item->id,
                        'purchase_order_item_id' => $outcome['result']['purchase_order_item_id'],
                        'goods_receipt_item_id' => $outcome['result']['goods_receipt_item_id'],
                        'exception_code' => $code,
                        'ordered_qty' => $outcome['result']['ordered_qty'],
                        'net_received_qty' => $outcome['result']['net_received_qty'],
                        'cumulative_billed_qty' => $outcome['result']['cumulative_billed_qty'],
                        'po_unit_price' => $outcome['result']['po_unit_price'],
                        'bill_net_unit_price' => $outcome['result']['bill_net_unit_price'],
                        'commercial_price_variance_base' => $outcome['result']['commercial_price_variance_base'],
                        'fx_rate_delta_base' => $outcome['result']['fx_rate_delta_base'],
                    ];
                }

                $lineResults[] = $outcome['result'];
            }

            $exceptionCount = $this->syncExceptions($bill, $exceptions);

            return [
                'bill_id' => (int) $bill->id,
                'status' => $this->overallStatus($lineResults),
                'items' => $lineResults,
                'exceptions' => $exceptionCount,
            ];
        });
    }

    /**
     * @param  EloquentCollection<int, SupplierBillItem>  $items
     * @param  array<int, list<GoodsReceiptItem>>  $grItemsByPo
     * @param  array<int, string>  $availableByGr
     * @return array<int, array<int, string>>
     */
    private function allocateFifoLines(
        EloquentCollection $items,
        bool $standaloneNonPo,
        array $grItemsByPo,
        array &$availableByGr,
    ): array {
        $allocationsByItem = [];

        foreach ($items as $item) {
            if (! $this->shouldAllocateFifo($item, $standaloneNonPo)) {
                continue;
            }

            $poItemId = (int) $item->purchase_order_item_id;
            $allocations = $this->allocateFifo(
                $this->dec($item->quantity),
                $grItemsByPo[$poItemId] ?? [],
                $availableByGr,
            );

            if ($allocations === []) {
                continue;
            }

            $primaryGrId = (int) array_key_first($allocations);
            $item->goods_receipt_item_id = $primaryGrId;
            $allocationsByItem[(int) $item->id] = $allocations;
        }

        return $allocationsByItem;
    }

    private function shouldAllocateFifo(SupplierBillItem $item, bool $standaloneNonPo): bool
    {
        if ($standaloneNonPo || (bool) $item->is_opening_balance) {
            return false;
        }

        return $this->isStockable($item)
            && $item->goods_receipt_item_id === null
            && $item->purchase_order_item_id !== null;
    }

    /**
     * @param  list<GoodsReceiptItem>  $fifoGrItems
     * @param  array<int, string>  $availableByGr
     * @return array<int, string>
     */
    private function allocateFifo(string $qty, array $fifoGrItems, array &$availableByGr): array
    {
        $remaining = $qty;
        $allocations = [];

        foreach ($fifoGrItems as $grItem) {
            if (bccomp($remaining, '0', 4) <= 0) {
                break;
            }

            $grItemId = (int) $grItem->id;
            $available = $availableByGr[$grItemId] ?? '0.0000';

            if (bccomp($available, '0', 4) <= 0) {
                continue;
            }

            $take = bccomp($remaining, $available, 4) <= 0 ? $remaining : $available;
            $allocations[$grItemId] = $take;
            $availableByGr[$grItemId] = bcsub($available, $take, 4);
            $remaining = bcsub($remaining, $take, 4);
        }

        return $allocations;
    }

    /**
     * @param  array<string, mixed>  $policy
     * @param  array<int, string>  $netReceivedByPo
     * @param  array<int, string>  $cumulativeByPo
     * @param  array<int, string>  $allocations
     * @return array{status: string, issues: list<string>, result: array<string, mixed>}
     */
    private function evaluateItem(
        SupplierBill $bill,
        SupplierBillItem $item,
        array $policy,
        bool $billIsPoLinked,
        bool $standaloneNonPo,
        ?PurchaseOrderItem $poItem,
        ?GoodsReceiptItem $grItem,
        ?int $poItemId,
        bool $hasConfirmedGr,
        array $netReceivedByPo,
        array $cumulativeByPo,
        array $allocations,
    ): array {
        $qty = $this->dec($item->quantity);
        $grItemId = $item->goods_receipt_item_id !== null ? (int) $item->goods_receipt_item_id : null;
        $billNetUnitPrice = $this->netUnitPrice($item->unit_price, $item->discount_percent);
        $isStockable = $this->isStockable($item);

        $result = [
            'supplier_bill_item_id' => (int) $item->id,
            'purchase_order_item_id' => $poItemId,
            'goods_receipt_item_id' => $grItemId,
            'ordered_qty' => null,
            'net_received_qty' => null,
            'cumulative_billed_qty' => null,
            'po_unit_price' => null,
            'bill_net_unit_price' => $billNetUnitPrice,
            'commercial_price_variance_base' => '0.0000',
            'fx_rate_delta_base' => '0.0000',
            'match_status' => SupplierBillItem::MATCH_STATUS_NOT_REQUIRED,
            'allocations' => $allocations,
        ];

        if ((bool) $item->is_opening_balance || $standaloneNonPo) {
            return $this->outcome($result, SupplierBillItem::MATCH_STATUS_NOT_REQUIRED, []);
        }

        if ($billIsPoLinked && $isStockable && $item->purchase_order_item_id === null) {
            return $this->outcome($result, self::STATUS_EXCEPTION_MISSING_PO_LINK, [self::STATUS_EXCEPTION_MISSING_PO_LINK]);
        }

        if (! $isStockable && $item->purchase_order_item_id === null && $item->goods_receipt_item_id === null) {
            return $this->outcome($result, SupplierBillItem::MATCH_STATUS_NOT_REQUIRED, []);
        }

        if ($poItem === null || $poItemId === null) {
            $status = $billIsPoLinked && $isStockable
                ? self::STATUS_EXCEPTION_MISSING_PO_LINK
                : SupplierBillItem::MATCH_STATUS_NOT_REQUIRED;

            return $this->outcome($result, $status, $status === SupplierBillItem::MATCH_STATUS_NOT_REQUIRED ? [] : [$status]);
        }

        return $this->evaluateMatchedPoItem(
            bill: $bill,
            item: $item,
            policy: $policy,
            poItem: $poItem,
            grItem: $grItem,
            hasConfirmedGr: $hasConfirmedGr,
            isStockable: $isStockable,
            qty: $qty,
            billNetUnitPrice: $billNetUnitPrice,
            netReceivedQty: $netReceivedByPo[$poItemId] ?? '0.0000',
            cumulativeBilledQty: $cumulativeByPo[$poItemId] ?? $qty,
            result: $result,
        );
    }

    /**
     * @param  array<string, mixed>  $policy
     * @param  array<string, mixed>  $result
     * @return array{status: string, issues: list<string>, result: array<string, mixed>}
     */
    private function evaluateMatchedPoItem(
        SupplierBill $bill,
        SupplierBillItem $item,
        array $policy,
        PurchaseOrderItem $poItem,
        ?GoodsReceiptItem $grItem,
        bool $hasConfirmedGr,
        bool $isStockable,
        string $qty,
        string $billNetUnitPrice,
        string $netReceivedQty,
        string $cumulativeBilledQty,
        array $result,
    ): array {
        $orderedQty = $this->dec($poItem->quantity);
        $poUnitPrice = $this->netUnitPrice($poItem->unit_price, $poItem->discount_percent);

        $result['ordered_qty'] = $orderedQty;
        $result['net_received_qty'] = $netReceivedQty;
        $result['cumulative_billed_qty'] = $cumulativeBilledQty;
        $result['po_unit_price'] = $poUnitPrice;

        $variance = $this->priceVariance(
            bill: $bill,
            poItem: $poItem,
            billNetUnitPrice: $billNetUnitPrice,
            poUnitPrice: $poUnitPrice,
            grItem: $grItem,
            matchedQty: $qty,
        );

        $result['commercial_price_variance_base'] = $variance['commercial'];
        $result['fx_rate_delta_base'] = $variance['fx_delta'];

        $issues = [];
        $requireGr = $isStockable && (bool) $policy['require_gr_for_stockable_items'];
        $missingGr = ($requireGr && ! $hasConfirmedGr)
            || ($isStockable && $item->goods_receipt_item_id !== null && $grItem === null);

        if ($missingGr) {
            $issues[] = self::STATUS_EXCEPTION_MISSING_GR;
        }

        $qtyExact = false;

        if (! $missingGr) {
            $qtyToleranceFactor = bcadd('1', bcdiv($policy['qty_tolerance_percent'], '100', 8), 8);
            $allowedOrdered = bcmul($orderedQty, $qtyToleranceFactor, 8);
            $allowedReceived = bcmul($netReceivedQty, $qtyToleranceFactor, 8);
            $useReceived = $hasConfirmedGr || $requireGr;
            $qtyExceeds = bccomp($cumulativeBilledQty, $allowedOrdered, 8) > 0
                || ($useReceived && bccomp($cumulativeBilledQty, $allowedReceived, 8) > 0);

            if ($qtyExceeds) {
                $issues[] = self::STATUS_EXCEPTION_QTY;
            }

            $qtyExact = bccomp(
                $cumulativeBilledQty,
                $useReceived ? $netReceivedQty : $orderedQty,
                4,
            ) === 0;
        }

        $priceWithinTolerance = $this->priceWithinTolerance(
            poUnitPrice: $poUnitPrice,
            commercialVarianceBase: $variance['commercial'],
            unitVariancePo: $variance['unit_variance_po'],
            priceTolerancePercent: $policy['price_tolerance_percent'],
            amountToleranceBase: $policy['amount_tolerance_base'],
        );
        $priceExact = bccomp($variance['commercial'], '0', 4) === 0;

        if (! $priceWithinTolerance) {
            $issues[] = self::STATUS_EXCEPTION_PRICE;
        }

        if ($issues !== []) {
            return $this->outcome($result, $issues[0], $issues);
        }

        $status = $qtyExact && $priceExact
            ? self::STATUS_MATCHED
            : self::STATUS_WITHIN_TOLERANCE;

        return $this->outcome($result, $status, []);
    }

    /**
     * @return array{commercial: string, fx_delta: string, unit_variance_po: string}
     */
    private function priceVariance(
        SupplierBill $bill,
        PurchaseOrderItem $poItem,
        string $billNetUnitPrice,
        string $poUnitPrice,
        ?GoodsReceiptItem $grItem,
        string $matchedQty,
    ): array {
        $purchaseOrder = $poItem->purchaseOrder;
        $billCurrency = strtoupper(trim((string) ($bill->currency ?? 'IDR')));
        $poCurrency = strtoupper(trim((string) $purchaseOrder->currency));
        $billRate = $this->rate($bill->exchange_rate);
        $poRate = $this->positiveRate($this->rate($purchaseOrder->exchange_rate));
        $sameCurrency = $billCurrency === $poCurrency;

        $billNetInPo = $sameCurrency
            ? $billNetUnitPrice
            : BcMath::round(bcdiv(bcmul($billNetUnitPrice, $billRate, 8), $poRate, 8), 4);
        $unitVariancePo = bcsub($billNetInPo, $poUnitPrice, 4);
        $varianceRate = $sameCurrency ? $billRate : $poRate;
        $commercialVariance = BcMath::round(
            bcmul(bcmul($unitVariancePo, $matchedQty, 8), $varianceRate, 8),
            4,
        );

        $fxDelta = '0.0000';
        $goodsReceipt = $grItem?->goodsReceipt;

        if ($grItem !== null && $goodsReceipt !== null) {
            $grRate = $this->rate($goodsReceipt->exchange_rate);
            $grUnitPrice = $this->dec($grItem->unit_price);
            $grCurrency = strtoupper(trim((string) $goodsReceipt->currency));

            if ($grCurrency !== $billCurrency) {
                $grUnitPrice = BcMath::round(
                    bcdiv(bcmul($grUnitPrice, $grRate, 8), $this->positiveRate($billRate), 8),
                    4,
                );
            }

            $rateDelta = bcsub($billRate, $grRate, 6);
            $fxDelta = BcMath::round(
                bcmul(bcmul($rateDelta, $matchedQty, 8), $grUnitPrice, 8),
                4,
            );
        }

        return [
            'commercial' => $commercialVariance,
            'fx_delta' => $fxDelta,
            'unit_variance_po' => $unitVariancePo,
        ];
    }

    private function priceWithinTolerance(
        string $poUnitPrice,
        string $commercialVarianceBase,
        string $unitVariancePo,
        string $priceTolerancePercent,
        string $amountToleranceBase,
    ): bool {
        if (bccomp($this->absValue($commercialVarianceBase), $amountToleranceBase, 4) <= 0) {
            return true;
        }

        if (bccomp($poUnitPrice, '0', 4) <= 0) {
            return bccomp($unitVariancePo, '0', 4) === 0;
        }

        $variancePercent = bcmul(bcdiv($this->absValue($unitVariancePo), $poUnitPrice, 8), '100', 8);

        return bccomp($variancePercent, $priceTolerancePercent, 4) <= 0;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  list<string>  $issues
     * @return array{status: string, issues: list<string>, result: array<string, mixed>}
     */
    private function outcome(array $result, string $status, array $issues): array
    {
        $result['match_status'] = $status;

        return ['status' => $status, 'issues' => $issues, 'result' => $result];
    }

    /**
     * @param  EloquentCollection<int, GoodsReceiptItem>  $grItemsById
     */
    private function resolveItemPoItemId(SupplierBillItem $item, EloquentCollection $grItemsById): ?int
    {
        if ($item->purchase_order_item_id !== null) {
            return (int) $item->purchase_order_item_id;
        }

        $grItem = $item->goods_receipt_item_id !== null ? $grItemsById->get((int) $item->goods_receipt_item_id) : null;

        if ($grItem !== null && $grItem->purchase_order_item_id !== null) {
            return (int) $grItem->purchase_order_item_id;
        }

        return null;
    }

    /**
     * @param  array<int, list<GoodsReceiptItem>>  $grItemsByPo
     * @param  EloquentCollection<int, GoodsReceiptItem>  $grItemsById
     */
    private function hasConfirmedGrForItem(
        SupplierBillItem $item,
        array $grItemsByPo,
        EloquentCollection $grItemsById,
    ): bool {
        if ($item->goods_receipt_item_id !== null) {
            return $grItemsById->has((int) $item->goods_receipt_item_id);
        }

        $poItemId = $item->purchase_order_item_id !== null ? (int) $item->purchase_order_item_id : null;

        return $poItemId !== null && ($grItemsByPo[$poItemId] ?? []) !== [];
    }

    private function isStockable(SupplierBillItem $item): bool
    {
        return $item->product_id !== null
            && $item->product !== null
            && $item->product->isStockable();
    }

    private function netUnitPrice(mixed $unitPrice, mixed $discountPercent): string
    {
        $price = $this->dec($unitPrice);
        $factor = bcsub('1', bcdiv($this->dec($discountPercent), '100', 8), 8);

        return BcMath::round(bcmul($price, $factor, 8), 4);
    }

    /**
     * @param  EloquentCollection<int, SupplierBillItem>  $items
     * @param  list<int>  $directGrIds
     * @return list<int>
     */
    private function resolvePoItemIds(EloquentCollection $items, array $directGrIds): array
    {
        $ids = $this->intIds($items->pluck('purchase_order_item_id')->all());

        if ($directGrIds !== []) {
            $ids = [
                ...$ids,
                ...$this->intIds(
                    GoodsReceiptItem::query()
                        ->whereIn('id', $directGrIds)
                        ->whereNotNull('purchase_order_item_id')
                        ->pluck('purchase_order_item_id')
                        ->all(),
                ),
            ];
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * @param  list<int>  $poItemIds
     * @param  list<int>  $directGrIds
     * @return EloquentCollection<int, GoodsReceiptItem>
     */
    private function loadCandidateGrItems(array $poItemIds, array $directGrIds, bool $lockRows): EloquentCollection
    {
        if ($poItemIds === [] && $directGrIds === []) {
            return new EloquentCollection;
        }

        $query = GoodsReceiptItem::query()
            ->with('goodsReceipt')
            ->select('goods_receipt_items.*')
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_items.goods_receipt_id')
            ->where('goods_receipts.status', 'confirmed')
            ->where(function ($query) use ($poItemIds, $directGrIds): void {
                if ($poItemIds !== []) {
                    $query->whereIn('goods_receipt_items.purchase_order_item_id', $poItemIds);

                    if ($directGrIds !== []) {
                        $query->orWhereIn('goods_receipt_items.id', $directGrIds);
                    }
                } elseif ($directGrIds !== []) {
                    $query->whereIn('goods_receipt_items.id', $directGrIds);
                }
            })
            ->orderBy('goods_receipt_items.id');

        if ($lockRows) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    /**
     * @param  EloquentCollection<int, GoodsReceiptItem>  $grItems
     * @return array{0: array<int, list<GoodsReceiptItem>>, 1: EloquentCollection<int, GoodsReceiptItem>}
     */
    private function groupGrItems(EloquentCollection $grItems): array
    {
        $byPo = [];

        foreach ($grItems as $grItem) {
            if ($grItem->purchase_order_item_id === null) {
                continue;
            }

            $byPo[(int) $grItem->purchase_order_item_id][] = $grItem;
        }

        foreach ($byPo as $poItemId => $list) {
            usort($list, static function (GoodsReceiptItem $a, GoodsReceiptItem $b): int {
                $keyA = $a->goodsReceipt->receipt_date->toDateString();
                $keyB = $b->goodsReceipt->receipt_date->toDateString();

                return $keyA === $keyB ? ($a->id <=> $b->id) : ($keyA <=> $keyB);
            });

            $byPo[$poItemId] = $list;
        }

        return [$byPo, $grItems->keyBy('id')];
    }

    /**
     * @param  list<int>  $grItemIds
     * @return array<int, string>
     */
    private function confirmedReturnQtyByGrItem(array $grItemIds): array
    {
        if ($grItemIds === []) {
            return [];
        }

        $rows = SupplierReturnItem::query()
            ->join('supplier_returns', 'supplier_returns.id', '=', 'supplier_return_items.supplier_return_id')
            ->where('supplier_returns.status', 'confirmed')
            ->whereIn('supplier_return_items.goods_receipt_item_id', $grItemIds)
            ->get(['supplier_return_items.goods_receipt_item_id', 'supplier_return_items.quantity_returned']);

        return $this->sumQtyByKey($rows, 'goods_receipt_item_id', 'quantity_returned');
    }

    /**
     * @param  list<int>  $grItemIds
     * @return array<int, string>
     */
    private function otherBilledQtyByGrItem(SupplierBill $bill, array $grItemIds): array
    {
        if ($grItemIds === []) {
            return [];
        }

        $rows = SupplierBillItem::query()
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_bill_items.supplier_bill_id')
            ->whereIn('supplier_bill_items.goods_receipt_item_id', $grItemIds)
            ->where('supplier_bills.id', '!=', $bill->id)
            ->whereNotIn('supplier_bills.status', self::UNALLOCATED_BILL_STATUSES)
            ->get(['supplier_bill_items.goods_receipt_item_id', 'supplier_bill_items.quantity']);

        return $this->sumQtyByKey($rows, 'goods_receipt_item_id', 'quantity');
    }

    /**
     * @param  EloquentCollection<int, SupplierBillItem>  $items
     * @param  list<int>  $poItemIds
     * @return array<int, string>
     */
    private function cumulativeBilledQtyByPo(
        SupplierBill $bill,
        EloquentCollection $items,
        array $poItemIds,
    ): array {
        if ($poItemIds === []) {
            return [];
        }

        $rows = SupplierBillItem::query()
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_bill_items.supplier_bill_id')
            ->whereIn('supplier_bill_items.purchase_order_item_id', $poItemIds)
            ->where('supplier_bills.id', '!=', $bill->id)
            ->whereNotIn('supplier_bills.status', self::EXCLUDED_BILL_STATUSES)
            ->get(['supplier_bill_items.purchase_order_item_id', 'supplier_bill_items.quantity']);

        $totals = $this->sumQtyByKey($rows, 'purchase_order_item_id', 'quantity');

        foreach ($items as $item) {
            if ($item->purchase_order_item_id === null) {
                continue;
            }

            $poItemId = (int) $item->purchase_order_item_id;
            $totals[$poItemId] = bcadd($totals[$poItemId] ?? '0.0000', $this->dec($item->quantity), 4);
        }

        return $totals;
    }

    /**
     * @param  array<int, list<GoodsReceiptItem>>  $grItemsByPo
     * @param  array<int, string>  $returnedByGr
     * @return array<int, string>
     */
    private function netReceivedQtyByPo(array $grItemsByPo, array $returnedByGr): array
    {
        $totals = [];

        foreach ($grItemsByPo as $poItemId => $list) {
            $total = '0.0000';

            foreach ($list as $grItem) {
                $grItemId = (int) $grItem->id;
                $net = bcsub($this->dec($grItem->quantity_accepted), $returnedByGr[$grItemId] ?? '0.0000', 4);
                $total = bcadd($total, $net, 4);
            }

            $totals[$poItemId] = $total;
        }

        return $totals;
    }

    /**
     * @param  EloquentCollection<int, GoodsReceiptItem>  $grItems
     * @param  EloquentCollection<int, SupplierBillItem>  $items
     * @param  array<int, string>  $returnedByGr
     * @param  array<int, string>  $otherBilledByGr
     * @return array<int, string>
     */
    private function availableQtyByGrItem(
        EloquentCollection $grItems,
        EloquentCollection $items,
        array $returnedByGr,
        array $otherBilledByGr,
    ): array {
        $reserved = [];

        foreach ($items as $item) {
            if ($item->goods_receipt_item_id === null) {
                continue;
            }

            $grItemId = (int) $item->goods_receipt_item_id;
            $reserved[$grItemId] = bcadd($reserved[$grItemId] ?? '0.0000', $this->dec($item->quantity), 4);
        }

        $available = [];

        foreach ($grItems as $grItem) {
            $grItemId = (int) $grItem->id;
            $net = bcsub($this->dec($grItem->quantity_accepted), $returnedByGr[$grItemId] ?? '0.0000', 4);
            $remaining = bcsub(
                bcsub($net, $otherBilledByGr[$grItemId] ?? '0.0000', 4),
                $reserved[$grItemId] ?? '0.0000',
                4,
            );
            $available[$grItemId] = bccomp($remaining, '0', 4) < 0 ? '0.0000' : $remaining;
        }

        return $available;
    }

    /**
     * @param  iterable<Model>  $rows
     * @return array<int, string>
     */
    private function sumQtyByKey(iterable $rows, string $keyColumn, string $quantityColumn): array
    {
        $totals = [];

        foreach ($rows as $row) {
            $keyValue = $row->getAttribute($keyColumn);

            if ($keyValue === null) {
                continue;
            }

            $key = (int) $keyValue;
            $totals[$key] = bcadd($totals[$key] ?? '0.0000', $this->dec($row->getAttribute($quantityColumn)), 4);
        }

        return $totals;
    }

    /**
     * @return array{qty_tolerance_percent: string, price_tolerance_percent: string, amount_tolerance_base: string, require_gr_for_stockable_items: bool}
     */
    private function resolvePolicy(SupplierBill $bill): array
    {
        $companyId = $this->resolveCompanyId($bill);
        $policy = $companyId === null
            ? null
            : ThreeWayMatchPolicy::query()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->first();

        return [
            'qty_tolerance_percent' => $this->dec($policy->qty_tolerance_percent ?? '0.0000'),
            'price_tolerance_percent' => $this->dec($policy->price_tolerance_percent ?? '1.0000'),
            'amount_tolerance_base' => $this->dec($policy->amount_tolerance_base ?? '10000.0000'),
            'require_gr_for_stockable_items' => $policy !== null
                ? (bool) $policy->require_gr_for_stockable_items
                : true,
        ];
    }

    private function resolveCompanyId(SupplierBill $bill): ?int
    {
        if ($bill->company_id !== null) {
            return (int) $bill->company_id;
        }

        $branchCompanyId = Branch::query()->whereKey($bill->branch_id)->value('company_id');

        if ($branchCompanyId !== null) {
            return (int) $branchCompanyId;
        }

        $defaultCompanyId = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        return $defaultCompanyId !== null ? (int) $defaultCompanyId : null;
    }

    /**
     * @param  list<array<string, mixed>>  $desired
     */
    private function syncExceptions(SupplierBill $bill, array $desired): int
    {
        $existing = SupplierBillMatchException::query()
            ->where('supplier_bill_id', $bill->id)
            ->get();

        $existingByKey = [];

        foreach ($existing as $row) {
            $key = ((int) ($row->supplier_bill_item_id ?? 0)) . '|' . $row->exception_code;
            $existingByKey[$key] = $row;
        }

        $companyId = $this->resolveCompanyId($bill);
        $keptIds = [];

        foreach ($desired as $data) {
            $key = ((int) ($data['supplier_bill_item_id'] ?? 0)) . '|' . $data['exception_code'];
            $attributes = [
                'company_id' => $companyId,
                'branch_id' => (int) $bill->branch_id,
                'supplier_bill_id' => (int) $bill->id,
                'supplier_bill_item_id' => $data['supplier_bill_item_id'] ?? null,
                'purchase_order_item_id' => $data['purchase_order_item_id'] ?? null,
                'goods_receipt_item_id' => $data['goods_receipt_item_id'] ?? null,
                'exception_code' => $data['exception_code'],
                'ordered_qty' => $data['ordered_qty'] ?? null,
                'net_received_qty' => $data['net_received_qty'] ?? null,
                'cumulative_billed_qty' => $data['cumulative_billed_qty'] ?? null,
                'po_unit_price' => $data['po_unit_price'] ?? null,
                'bill_net_unit_price' => $data['bill_net_unit_price'] ?? null,
                'commercial_price_variance_base' => $data['commercial_price_variance_base'] ?? '0.0000',
                'fx_rate_delta_base' => $data['fx_rate_delta_base'] ?? '0.0000',
                'book_code' => 'STATUTORY',
                'status' => SupplierBillMatchException::STATUS_OPEN,
            ];

            $model = $existingByKey[$key] ?? null;

            if ($model !== null) {
                $model->update($attributes);
                $keptIds[] = (int) $model->id;
            } else {
                $created = SupplierBillMatchException::query()->create($attributes);
                $keptIds[] = (int) $created->id;
            }
        }

        foreach ($existing as $row) {
            if (! in_array((int) $row->id, $keptIds, true)) {
                $row->delete();
            }
        }

        return count($keptIds);
    }

    /**
     * @param  list<array<string, mixed>>  $lineResults
     */
    private function overallStatus(array $lineResults): string
    {
        $statuses = array_column($lineResults, 'match_status');

        if (array_filter($statuses, static fn (mixed $status): bool => str_starts_with((string) $status, 'exception_')) !== []) {
            return 'exception';
        }

        if (in_array(self::STATUS_WITHIN_TOLERANCE, $statuses, true)) {
            return self::STATUS_WITHIN_TOLERANCE;
        }

        if (in_array(self::STATUS_MATCHED, $statuses, true)) {
            return self::STATUS_MATCHED;
        }

        return SupplierBillItem::MATCH_STATUS_NOT_REQUIRED;
    }

    private function dec(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.0000';
        }

        return bcadd((string) $value, '0', 4);
    }

    private function rate(mixed $value): string
    {
        $text = trim((string) ($value ?? '1'));

        return $text === '' ? '1.000000' : bcadd($text, '0', 6);
    }

    private function positiveRate(string $rate): string
    {
        return bccomp($rate, '0', 6) > 0 ? $rate : '1.000000';
    }

    private function absValue(string $value): string
    {
        return bccomp($value, '0', 4) < 0 ? ltrim($value, '-') : $value;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return list<int>
     */
    private function intIds(array $values): array
    {
        $ids = [];

        foreach ($values as $value) {
            if ($value !== null && $value !== '') {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }
}

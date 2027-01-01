<?php

namespace App\Actions\PurchaseRfqs;

use App\Models\PurchaseRfq;
use App\Models\PurchaseRfqItem;
use App\Models\PurchaseRfqQuote;
use App\Models\PurchaseRfqSupplier;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Collection;

/**
 * Matriks perbandingan penawaran RFQ side-by-side dengan BCMath (#2300).
 */
class BuildPurchaseRfqComparisonAction
{
    /**
     * @return array<string, mixed>
     */
    public function execute(PurchaseRfq $purchaseRfq): array
    {
        $purchaseRfq->loadMissing(['items', 'suppliers.supplier', 'quotes']);

        /** @var Collection<int, PurchaseRfqItem> $items */
        $items = $purchaseRfq->items->sortBy('id')->values();
        /** @var Collection<int, PurchaseRfqSupplier> $suppliers */
        $suppliers = $purchaseRfq->suppliers->sortBy('id')->values();
        /** @var Collection<int, PurchaseRfqQuote> $quotes */
        $quotes = $purchaseRfq->quotes;

        $quotesByItem = $quotes->groupBy('purchase_rfq_item_id');
        $supplierIdsByPivot = $suppliers->pluck('supplier_id', 'id');

        $lowestByItem = [];
        $fastestByItem = [];

        foreach ($items as $item) {
            $lowest = null;
            $fastest = null;

            foreach ($quotesByItem->get($item->id, collect()) as $quote) {
                $price = (string) $quote->unit_price;

                if ($lowest === null || bccomp($price, $lowest, 4) < 0) {
                    $lowest = $price;
                }

                if ($quote->lead_time_days !== null) {
                    $days = (int) $quote->lead_time_days;

                    if ($fastest === null || $days < $fastest) {
                        $fastest = $days;
                    }
                }
            }

            $lowestByItem[$item->id] = $lowest;
            $fastestByItem[$item->id] = $fastest;
        }

        $itemPayloads = [];

        foreach ($items as $item) {
            $itemQuotes = $quotesByItem->get($item->id, collect());

            $itemPayloads[] = [
                'id' => $item->id,
                'purchase_rfq_item_id' => $item->id,
                'product_id' => $item->product_id,
                'unit_id' => $item->unit_id,
                'description' => $item->description,
                'quantity' => (string) $item->quantity,
                'target_unit_price' => $item->target_unit_price !== null ? (string) $item->target_unit_price : null,
                'lowest_unit_price' => $lowestByItem[$item->id],
                'fastest_lead_time_days' => $fastestByItem[$item->id],
                'quotes' => $itemQuotes
                    ->map(fn (PurchaseRfqQuote $quote): array => $this->quotePayload(
                        $quote,
                        $item,
                        (int) ($supplierIdsByPivot[$quote->purchase_rfq_supplier_id] ?? 0),
                        $lowestByItem[$item->id],
                        $fastestByItem[$item->id],
                    ))
                    ->values()
                    ->all(),
            ];
        }

        $supplierPayloads = [];
        $eligible = [];

        foreach ($suppliers as $pivot) {
            $pivotQuotes = $quotes
                ->where('purchase_rfq_supplier_id', $pivot->id)
                ->keyBy('purchase_rfq_item_id');

            $total = '0.00';
            $totalLeadTimeDays = 0;
            $hasLeadTime = false;
            $maxLeadTimeDays = null;
            $quotedCount = 0;
            $quotePayloads = [];

            foreach ($items as $item) {
                /** @var PurchaseRfqQuote|null $quote */
                $quote = $pivotQuotes->get($item->id);

                if ($quote === null) {
                    continue;
                }

                $quotedCount++;
                $lineTotal = $this->lineTotal($item, $quote);
                $total = bcadd($total, $lineTotal, 2);

                if ($quote->lead_time_days !== null) {
                    $days = (int) $quote->lead_time_days;
                    $totalLeadTimeDays += $days;
                    $hasLeadTime = true;
                    $maxLeadTimeDays = $maxLeadTimeDays === null ? $days : max($maxLeadTimeDays, $days);
                }

                $quotePayloads[] = [
                    ...$this->quotePayload(
                        $quote,
                        $item,
                        (int) $pivot->supplier_id,
                        $lowestByItem[$item->id],
                        $fastestByItem[$item->id],
                    ),
                    'line_total' => $lineTotal,
                ];
            }

            $complete = $items->count() > 0 && $quotedCount === $items->count();

            $supplierPayloads[] = [
                'purchase_rfq_supplier_id' => $pivot->id,
                'supplier_id' => (int) $pivot->supplier_id,
                'supplier_name' => $pivot->supplier?->name,
                'status' => $pivot->status,
                'complete' => $complete,
                'is_complete' => $complete,
                'quoted_items_count' => $quotedCount,
                'total_items_count' => $items->count(),
                'total_amount' => $total,
                'total' => $total,
                'total_lead_time_days' => $hasLeadTime ? $totalLeadTimeDays : null,
                'max_lead_time_days' => $maxLeadTimeDays,
                'is_recommended' => false,
                'quotes' => $quotePayloads,
            ];

            if ($complete) {
                $eligible[] = [
                    'index' => count($supplierPayloads) - 1,
                    'total' => $total,
                    'max_lead_time_days' => $maxLeadTimeDays,
                    'supplier_id' => (int) $pivot->supplier_id,
                    'purchase_rfq_supplier_id' => $pivot->id,
                ];
            }
        }

        $best = null;

        foreach ($eligible as $candidate) {
            if ($best === null) {
                $best = $candidate;

                continue;
            }

            $comparison = bccomp($candidate['total'], $best['total'], 2);

            if ($comparison < 0) {
                $best = $candidate;

                continue;
            }

            if ($comparison === 0) {
                $candidateLead = $candidate['max_lead_time_days'] ?? PHP_INT_MAX;
                $bestLead = $best['max_lead_time_days'] ?? PHP_INT_MAX;

                if ($candidateLead < $bestLead
                    || ($candidateLead === $bestLead && $candidate['supplier_id'] < $best['supplier_id'])) {
                    $best = $candidate;
                }
            }
        }

        $recommendedSupplierId = null;
        $recommendedPivotId = null;
        $recommendedTotal = null;

        if ($best !== null) {
            $supplierPayloads[$best['index']]['is_recommended'] = true;
            $recommendedSupplierId = $best['supplier_id'];
            $recommendedPivotId = $best['purchase_rfq_supplier_id'];
            $recommendedTotal = $best['total'];
        }

        $matrix = [
            'items' => $itemPayloads,
            'suppliers' => $supplierPayloads,
            'recommended_supplier_id' => $recommendedSupplierId,
            'recommended_purchase_rfq_supplier_id' => $recommendedPivotId,
            'recommended_total_amount' => $recommendedTotal,
        ];

        return [
            'purchase_rfq_id' => $purchaseRfq->id,
            'purchase_rfq_ulid' => $purchaseRfq->ulid,
            'status' => $purchaseRfq->status,
            'currency_code' => $purchaseRfq->currency_code,
            ...$matrix,
            'matrix' => $matrix,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quotePayload(
        PurchaseRfqQuote $quote,
        PurchaseRfqItem $item,
        int $supplierId,
        ?string $lowestUnitPrice,
        ?int $fastestLeadTimeDays,
    ): array {
        $unitPrice = (string) $quote->unit_price;

        return [
            'id' => $quote->id,
            'purchase_rfq_quote_id' => $quote->id,
            'purchase_rfq_supplier_id' => $quote->purchase_rfq_supplier_id,
            'purchase_rfq_item_id' => $item->id,
            'item_id' => $item->id,
            'supplier_id' => $supplierId,
            'unit_price' => $unitPrice,
            'lead_time_days' => $quote->lead_time_days !== null ? (int) $quote->lead_time_days : null,
            'validity_date' => $quote->validity_date?->toDateString(),
            'notes' => $quote->notes,
            'is_selected' => (bool) $quote->is_selected,
            'line_total' => $this->lineTotal($item, $quote),
            'is_lowest_unit_price' => $lowestUnitPrice !== null && bccomp($unitPrice, $lowestUnitPrice, 4) === 0,
            'is_fastest_lead_time' => $fastestLeadTimeDays !== null
                && $quote->lead_time_days !== null
                && (int) $quote->lead_time_days === $fastestLeadTimeDays,
        ];
    }

    private function lineTotal(PurchaseRfqItem $item, PurchaseRfqQuote $quote): string
    {
        return BcMath::round(bcmul((string) $item->quantity, (string) $quote->unit_price, 8), 2);
    }
}

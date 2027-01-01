<?php

namespace App\Actions\PurchaseOrders;

use App\Actions\Concerns\CalculatesTransactionLineTotals;
use App\Actions\Concerns\RecreatesItems;
use App\Models\PurchaseOrder;
use App\Models\TaxRule;
use App\Services\Inventory\ProductUnitFactorResolver;
use App\Services\Tax\PurchaseLineTaxCalculator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class SyncPurchaseOrderItemsAction
{
    use CalculatesTransactionLineTotals;
    use RecreatesItems;

    public function __construct(
        private readonly ProductUnitFactorResolver $unitFactors,
        private readonly PurchaseLineTaxCalculator $purchaseLineTax,
    ) {}

    public function execute(PurchaseOrder $purchaseOrder, array $items): void
    {
        $factors = $this->unitFactors->forItems($items);
        $taxRules = $this->loadTaxRules($items);
        $lineSummaries = [];
        $hasTaxRule = false;

        $normalized = $this->recreateItems($purchaseOrder->items(), $items, function (array $item, int|string $index) use ($factors, $taxRules, &$lineSummaries, &$hasTaxRule): array {
            $quantity = (float) $item['quantity'];
            $unitPrice = (float) $item['unit_price'];
            $discountPercent = (float) ($item['discount_percent'] ?? 0);
            $taxRuleId = isset($item['tax_rule_id']) && $item['tax_rule_id'] !== '' ? (int) $item['tax_rule_id'] : null;
            $taxRule = $taxRuleId !== null ? $taxRules->get($taxRuleId) : null;

            if ($taxRule instanceof TaxRule) {
                $hasTaxRule = true;
                $taxCalc = $this->purchaseLineTax->calculate(
                    $item['quantity'],
                    $item['unit_price'],
                    $item['discount_percent'] ?? '0',
                    $taxRule,
                );
                $lineSummaries[] = $taxCalc;

                return [
                    'purchase_request_item_id' => $item['purchase_request_item_id'] ?? null,
                    'product_id' => (int) $item['product_id'],
                    'unit_id' => (int) $item['unit_id'],
                    'conversion_factor' => $factors[$index],
                    'quantity' => $quantity,
                    'quantity_received' => 0,
                    'unit_price' => $unitPrice,
                    'discount_percent' => $discountPercent,
                    'tax_percent' => $taxCalc['tax_percent'],
                    'tax_rule_id' => $taxCalc['tax_rule_id'],
                    'dpp_multiplier_snapshot' => $taxCalc['dpp_multiplier_snapshot'],
                    'dpp_amount' => $taxCalc['dpp_amount'],
                    'tax_amount' => $taxCalc['tax_amount'],
                    'line_total' => $taxCalc['line_total'],
                    'notes' => $item['notes'] ?? null,
                ];
            }

            $taxPercent = (float) ($item['tax_percent'] ?? 0);
            $lineTotal = $this->calculateLineTotal($quantity, $unitPrice, $discountPercent, $taxPercent);
            $lineSummaries[] = $this->purchaseLineTax->summarizeLegacyLine(
                $item['quantity'],
                $item['unit_price'],
                $item['discount_percent'] ?? '0',
                $lineTotal,
            );

            return [
                'purchase_request_item_id' => $item['purchase_request_item_id'] ?? null,
                'product_id' => (int) $item['product_id'],
                'unit_id' => (int) $item['unit_id'],
                'conversion_factor' => $factors[$index],
                'quantity' => $quantity,
                'quantity_received' => 0,
                'unit_price' => $unitPrice,
                'discount_percent' => $discountPercent,
                'tax_percent' => $taxPercent,
                'tax_rule_id' => null,
                'dpp_multiplier_snapshot' => null,
                'dpp_amount' => null,
                'tax_amount' => null,
                'line_total' => $lineTotal,
                'notes' => $item['notes'] ?? null,
            ];
        });

        $totals = $hasTaxRule
            ? $this->purchaseLineTax->sumHeaderTotals($lineSummaries)
            : $this->calculateHeaderTotals($normalized);

        $purchaseOrder->update($totals);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return EloquentCollection<int, TaxRule>
     */
    private function loadTaxRules(array $items): EloquentCollection
    {
        $ids = [];

        foreach ($items as $item) {
            if (isset($item['tax_rule_id']) && $item['tax_rule_id'] !== '') {
                $ids[] = (int) $item['tax_rule_id'];
            }
        }

        return TaxRule::query()->whereKey(array_values(array_unique($ids)))->get()->keyBy('id');
    }
}

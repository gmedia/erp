<?php

namespace App\Actions\SupplierBills;

use App\Actions\Concerns\CalculatesTransactionLineTotals;
use App\Actions\Concerns\RecreatesItems;
use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Models\PurchaseOrderItem;
use App\Models\SupplierBill;
use App\Models\TaxRule;
use App\Services\Tax\PurchaseLineTaxCalculator;
use App\Support\Projects\ProjectCostTagGuard;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class SyncSupplierBillItemsAction
{
    use CalculatesTransactionLineTotals;
    use RecreatesItems;
    use SnapshotsDocumentFx;

    public function __construct(
        private readonly PurchaseLineTaxCalculator $purchaseLineTax,
    ) {}

    public function execute(SupplierBill $supplierBill, array $items): void
    {
        // T4C-PR3a (#1105): tag proyek per item (opsional), satu perusahaan dengan tagihan.
        $supplierBill->loadMissing('branch:id,company_id');
        $billCompanyId = $supplierBill->branch->company_id ?? $supplierBill->company_id;
        ProjectCostTagGuard::assertLines(
            $items,
            $billCompanyId !== null ? (int) $billCompanyId : null,
            'items',
            (int) $supplierBill->branch_id,
        );

        $poItems = $this->loadPurchaseOrderItems($items);
        $taxRules = $this->loadTaxRules($items);
        $lineSummaries = [];
        $hasTaxRule = false;

        $normalized = $this->recreateItems($supplierBill->items(), $items, function (array $item) use ($poItems, $taxRules, &$lineSummaries, &$hasTaxRule): array {
            $quantity = (float) $item['quantity'];
            $unitPrice = (float) $item['unit_price'];
            $discountPercent = (float) ($item['discount_percent'] ?? 0);
            $poItemId = isset($item['purchase_order_item_id']) && $item['purchase_order_item_id'] !== ''
                ? (int) $item['purchase_order_item_id']
                : null;
            $poItem = $poItemId !== null ? $poItems->get($poItemId) : null;

            [$taxRule, $dppMultiplierOverride] = $this->resolveTaxRuleForItem($item, $poItem, $taxRules);

            if ($taxRule instanceof TaxRule) {
                $hasTaxRule = true;
                $taxCalc = $this->purchaseLineTax->calculate(
                    $item['quantity'],
                    $item['unit_price'],
                    $item['discount_percent'] ?? '0',
                    $taxRule,
                    $dppMultiplierOverride,
                );
                $lineSummaries[] = $taxCalc;
                $taxPercent = $taxCalc['tax_percent'];
                $taxRuleId = $taxCalc['tax_rule_id'];
                $dppMultiplierSnapshot = $taxCalc['dpp_multiplier_snapshot'];
                $dppAmount = $taxCalc['dpp_amount'];
                $taxAmount = $taxCalc['tax_amount'];
                $lineTotal = $taxCalc['line_total'];
            } else {
                $taxPercent = (float) ($item['tax_percent'] ?? 0);
                $taxRuleId = null;
                $dppMultiplierSnapshot = null;
                $dppAmount = null;
                $taxAmount = null;
                $lineTotal = $this->calculateLineTotal($quantity, $unitPrice, $discountPercent, $taxPercent);
                $lineSummaries[] = $this->purchaseLineTax->summarizeLegacyLine(
                    $item['quantity'],
                    $item['unit_price'],
                    $item['discount_percent'] ?? '0',
                    $lineTotal,
                );
            }

            return [
                'product_id' => isset($item['product_id']) ? (int) $item['product_id'] : null,
                'account_id' => (int) $item['account_id'],
                'description' => $item['description'],
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'discount_percent' => $discountPercent,
                'tax_percent' => $taxPercent,
                'tax_rule_id' => $taxRuleId,
                'dpp_multiplier_snapshot' => $dppMultiplierSnapshot,
                'dpp_amount' => $dppAmount,
                'tax_amount' => $taxAmount,
                'line_total' => $lineTotal,
                'goods_receipt_item_id' => $item['goods_receipt_item_id'] ?? null,
                // Tautan baris PO (tagihan vendor, #1295) wajib ikut tersimpan saat staf AP
                // menyunting/mengonfirmasi; tanpa ini sisa kuantitas PO kembali penuh (tagih ganda).
                'purchase_order_item_id' => $poItemId,
                'project_id' => $item['project_id'] ?? null,
                'project_task_id' => ($item['project_id'] ?? null) !== null ? ($item['project_task_id'] ?? null) : null,
                'notes' => $item['notes'] ?? null,
            ];
        });

        // Baris pajak menunjuk id baris tagihan; membuat ulang baris pada tagihan belum terposting
        // membuat rincian lama yatim. Tagihan terposting tidak disentuh (#2312).
        if ($supplierBill->journal_entry_id === null) {
            $supplierBill->taxDocumentLines()->delete();
        }

        $totals = $hasTaxRule
            ? $this->purchaseLineTax->sumHeaderTotals($lineSummaries)
            : $this->calculateHeaderTotals($normalized);

        $amountDue = $hasTaxRule
            ? bcsub($totals['grand_total'], (string) ($supplierBill->amount_paid ?? '0'), 2)
            : (string) ((float) $totals['grand_total'] - (float) $supplierBill->amount_paid);

        $supplierBill->update(array_merge($totals, [
            'amount_due' => $amountDue,
        ], $this->fxSnapshot(
            $supplierBill,
            $totals['subtotal'],
            $totals['tax_amount'],
            $totals['grand_total'],
            'bill_date',
        )));
    }

    /**
     * Draft PUT tanpa items: kurs & base_* dihitung ulang dari total tersimpan (B4).
     *
     * @param  array<string, mixed>  $changes
     */
    public function refreshHeaderFx(SupplierBill $supplierBill, array $changes, bool $currencyChanged): void
    {
        $this->refreshInvoiceLikeFx($supplierBill, $changes, 'bill_date', $currencyChanged);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  EloquentCollection<int, TaxRule>  $taxRules
     * @return array{0: TaxRule|null, 1: string|null}
     */
    private function resolveTaxRuleForItem(array $item, ?PurchaseOrderItem $poItem, EloquentCollection $taxRules): array
    {
        if (array_key_exists('tax_rule_id', $item)) {
            $explicitId = $item['tax_rule_id'] !== null && $item['tax_rule_id'] !== ''
                ? (int) $item['tax_rule_id']
                : null;

            if ($explicitId === null) {
                return [null, null];
            }

            // Baris PO yang sama membawa snapshot DPP; UI mengirim tax_rule_id eksplisit saat
            // memilih baris PO, jadi snapshot PO tetap diutamakan meski aturan live sudah berubah.
            $snapshotOverride = $poItem !== null
                && $poItem->tax_rule_id !== null
                && (int) $poItem->tax_rule_id === $explicitId
                && $poItem->dpp_multiplier_snapshot !== null
                ? (string) $poItem->dpp_multiplier_snapshot
                : null;

            return [$taxRules->get($explicitId), $snapshotOverride];
        }

        if ($poItem !== null && $poItem->tax_rule_id !== null && $poItem->taxRule instanceof TaxRule) {
            return [
                $poItem->taxRule,
                $poItem->dpp_multiplier_snapshot !== null ? (string) $poItem->dpp_multiplier_snapshot : null,
            ];
        }

        return [null, null];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return EloquentCollection<int, PurchaseOrderItem>
     */
    private function loadPurchaseOrderItems(array $items): EloquentCollection
    {
        $ids = [];

        foreach ($items as $item) {
            if (isset($item['purchase_order_item_id']) && $item['purchase_order_item_id'] !== '') {
                $ids[] = (int) $item['purchase_order_item_id'];
            }
        }

        if ($ids === []) {
            return new EloquentCollection;
        }

        return PurchaseOrderItem::query()
            ->with('taxRule')
            ->whereKey(array_values(array_unique($ids)))
            ->get()
            ->keyBy('id');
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

        if ($ids === []) {
            return new EloquentCollection;
        }

        return TaxRule::query()->whereKey(array_values(array_unique($ids)))->get()->keyBy('id');
    }
}

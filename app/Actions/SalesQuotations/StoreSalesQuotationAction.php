<?php

namespace App\Actions\SalesQuotations;

use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationItem;
use App\Models\TaxRule;
use App\Services\Tax\TaxRuleLookupService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Membuat penawaran penjualan beserta barisnya dalam satu transaksi.
 *
 * - Nomor dokumen otomatis (kode `sales_quotation`) bila tidak dikirim.
 * - Harga baris: bila `unit_price` kosong dan produk ada, memakai ResolveProductPriceAction.
 * - Pajak baris: tarif diambil dari baris `tax_rules` yang berlaku (TaxRuleLookupService),
 *   tidak pernah dari konstanta kode.
 */
class StoreSalesQuotationAction
{
    public function __construct(
        private readonly GenerateDocumentNumberAction $numbers,
        private readonly ResolveProductPriceAction $prices,
        private readonly TaxRuleLookupService $taxRules,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  Atribut header tervalidasi (tanpa `items`).
     * @param  list<array<string, mixed>>  $items  Baris tervalidasi.
     */
    public function execute(array $attributes, array $items, ?int $createdBy): SalesQuotation
    {
        return TransactionRetrier::run(function () use ($attributes, $items, $createdBy): SalesQuotation {
            $quotationDate = Carbon::parse($attributes['quotation_date']);

            $quotation = SalesQuotation::query()->create([
                ...$attributes,
                'quotation_number' => $attributes['quotation_number'] ?? $this->numbers->execute(
                    documentType: 'sales_quotation',
                    branchId: (int) $attributes['branch_id'],
                    date: $quotationDate,
                    companyId: (int) ($attributes['company_id'] ?? DocumentSequence::DEFAULT_COMPANY_ID),
                ),
                'currency' => 'IDR',
                'status' => $attributes['status'] ?? SalesQuotation::STATUS_DRAFT,
                'created_by' => $createdBy,
                'subtotal' => 0,
                'discount_amount' => 0,
                'tax_amount' => 0,
                'grand_total' => 0,
            ]);

            $quotation->setRelation('customer', $quotation->customer()->first());

            $totals = $this->syncItems($quotation, $items, $quotationDate);

            $quotation->forceFill($totals)->save();

            return $quotation;
        }, 'concurrency.conflict');
    }

    /**
     * Sinkron ulang baris & total untuk penawaran draft (dipakai saat update).
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function syncItemsOnly(SalesQuotation $quotation, array $items): void
    {
        $quotation->setRelation('customer', $quotation->customer()->first());

        $totals = $this->syncItems($quotation, $items, Carbon::parse($quotation->quotation_date));

        $quotation->forceFill($totals)->save();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{subtotal: string, discount_amount: string, tax_amount: string, grand_total: string}
     */
    private function syncItems(SalesQuotation $quotation, array $items, Carbon $quotationDate): array
    {
        $subtotal = '0';
        $discount = '0';
        $tax = '0';
        $grand = '0';

        foreach ($items as $index => $row) {
            $product = isset($row['product_id']) ? Product::query()->find((int) $row['product_id']) : null;
            $quantity = (string) $row['quantity'];
            $resolved = $this->resolveUnitPrice($row, $product, $quotation, $quotationDate, $quantity);
            $calc = $this->calculateLine($row, $resolved['unit_price'], $quantity, $quotationDate);

            SalesQuotationItem::query()->create([
                'sales_quotation_id' => $quotation->id,
                'product_id' => $product?->id,
                'item_type' => $row['item_type'] ?? SalesQuotationItem::TYPE_STOCKABLE,
                'unit_id' => $row['unit_id'] ?? null,
                'account_id' => $row['account_id'] ?? null,
                'description' => $row['description'] ?? ($product !== null ? $product->name : ''),
                'quantity' => $quantity,
                'unit_price' => $resolved['unit_price'],
                'price_source' => $resolved['price_source'],
                'discount_percent' => $row['discount_percent'] ?? 0,
                'tax_group_id' => $row['tax_group_id'] ?? null,
                'tax_rule_id' => $calc['tax_rule_id'],
                'tax_percent' => $calc['tax_percent'],
                'is_tax_inclusive' => $calc['is_tax_inclusive'],
                'tax_amount' => $calc['tax_amount'],
                'line_total' => $calc['line_total'],
                'sort_order' => $row['sort_order'] ?? $index,
            ]);

            $subtotal = bcadd($subtotal, $calc['gross'], 2);
            $discount = bcadd($discount, $calc['discount'], 2);
            $tax = bcadd($tax, $calc['tax_amount'], 2);
            $grand = bcadd($grand, $calc['line_total'], 2);
        }

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'grand_total' => $grand,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{unit_price: string, price_source: string}
     */
    private function resolveUnitPrice(array $row, ?Product $product, SalesQuotation $quotation, Carbon $date, string $quantity): array
    {
        if (isset($row['unit_price']) && $row['unit_price'] !== '') {
            return [
                'unit_price' => (string) $row['unit_price'],
                'price_source' => $row['price_source'] ?? SalesQuotationItem::PRICE_SOURCE_MANUAL_OVERRIDE,
            ];
        }

        if ($product === null) {
            return ['unit_price' => '0', 'price_source' => SalesQuotationItem::PRICE_SOURCE_MANUAL_OVERRIDE];
        }

        $resolved = $this->prices->execute(
            product: $product,
            customerCategoryId: $quotation->customer->category_id,
            branchId: $quotation->branch_id,
            transactionDate: $date,
            quantity: $quantity,
        );

        return [
            'unit_price' => $resolved['unit_price'],
            'price_source' => $resolved['price_source'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{
     *     gross: string, discount: string, tax_amount: string, line_total: string,
     *     tax_rule_id: int|null, tax_percent: string, is_tax_inclusive: bool
     * }
     */
    private function calculateLine(array $row, string $unitPrice, string $quantity, Carbon $date): array
    {
        $gross = bcmul($quantity, $unitPrice, 2);
        $discountPercent = (string) ($row['discount_percent'] ?? '0');
        $discount = bcdiv(bcmul($gross, $discountPercent, 4), '100', 2);
        $base = bcsub($gross, $discount, 2);

        $rule = $this->resolveTaxRule($row, $date);
        $taxPercent = $rule?->rate_percent !== null ? (string) $rule->rate_percent : '0';
        $isInclusive = $rule !== null && (bool) $rule->is_inclusive;

        // Pajak eksklusif: ditambahkan ke DPP. Inklusif: sudah termasuk dalam baris (dihitung mundur).
        if ($isInclusive) {
            $tax = bcdiv(bcmul($base, $taxPercent, 4), bcadd('100', $taxPercent, 4), 2);
            $lineTotal = $base;
        } else {
            $tax = bcdiv(bcmul($base, $taxPercent, 4), '100', 2);
            $lineTotal = bcadd($base, $tax, 2);
        }

        return [
            'gross' => $gross,
            'discount' => $discount,
            'tax_amount' => $tax,
            'line_total' => $lineTotal,
            'tax_rule_id' => $rule?->id,
            'tax_percent' => $taxPercent,
            'is_tax_inclusive' => $isInclusive,
        ];
    }

    /**
     * Aturan pajak yang berlaku pada tanggal penawaran. `tax_rule_id` eksplisit diutamakan bila
     * masih berlaku pada grup yang sama; jika tidak, memakai aturan pertama dari grup pajak.
     */
    private function resolveTaxRule(array $row, Carbon $date): ?TaxRule
    {
        $taxGroupId = $row['tax_group_id'] ?? null;

        if ($taxGroupId === null) {
            return null;
        }

        $rules = $this->taxRules->activeRulesFor((int) $taxGroupId, $date);

        if (isset($row['tax_rule_id'])) {
            $explicit = $rules->firstWhere('id', (int) $row['tax_rule_id']);

            if ($explicit !== null) {
                return $explicit;
            }
        }

        return $rules->first();
    }
}

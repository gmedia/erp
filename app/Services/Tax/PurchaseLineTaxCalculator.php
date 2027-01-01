<?php

namespace App\Services\Tax;

use App\Models\SupplierBillItem;
use App\Models\TaxRule;
use App\Support\Accounting\BcMath;

/**
 * Perhitungan snapshot aturan pajak untuk baris pembelian (PO & tagihan pemasok, #2272).
 *
 * Memakai TaxCalculatorService sebagai sumber tunggal rumus DPP/tarif/inklusif/eksklusif
 * (mendukung PMK 131/2024 dpp_multiplier tanpa konstanta kode) dan BCMath untuk penjumlahan.
 */
class PurchaseLineTaxCalculator
{
    public const INPUT_VAT_TYPE = 'ppn_input';

    public function __construct(
        private readonly TaxCalculatorService $taxCalculator,
    ) {}

    /**
     * @return array{
     *     subtotal_contribution: string,
     *     discount_amount: string,
     *     tax_rule_id: int,
     *     dpp_multiplier_snapshot: string,
     *     dpp_amount: string,
     *     tax_percent: string,
     *     tax_amount: string,
     *     line_total: string,
     *     base_amount: string,
     * }
     */
    public function calculate(
        string|int|float $quantity,
        string|int|float $unitPrice,
        string|int|float $discountPercent,
        TaxRule $taxRule,
        ?string $dppMultiplierOverride = null,
    ): array {
        $gross = $this->lineGross($quantity, $unitPrice);
        $discount = $this->lineDiscount($gross, $discountPercent);
        $commercialInput = bcsub($gross, $discount, 2);

        $effectiveRule = $this->ruleWithMultiplier($taxRule, $dppMultiplierOverride);
        $calc = $this->taxCalculator->calculate($effectiveRule, $commercialInput, 1);

        $baseAmount = $this->formatMoney($calc['base_amount']);
        $dppAmount = $this->formatMoney($calc['dpp_amount']);
        $taxAmount = $this->formatMoney($calc['tax_amount']);
        $lineTotal = $effectiveRule->is_inclusive
            ? $commercialInput
            : bcadd($baseAmount, $taxAmount, 2);

        // Untuk mode inklusif, subtotal + (-discount) = baseAmount sehingga
        // subtotal - discount + tax_amount === line_total.
        $subtotalContribution = $effectiveRule->is_inclusive
            ? bcadd($baseAmount, $discount, 2)
            : $gross;

        return [
            'subtotal_contribution' => $subtotalContribution,
            'discount_amount' => $discount,
            'tax_rule_id' => (int) $taxRule->id,
            'dpp_multiplier_snapshot' => (string) $effectiveRule->dpp_multiplier,
            'dpp_amount' => $dppAmount,
            'tax_percent' => BcMath::round((string) $effectiveRule->rate_percent, 2),
            'tax_amount' => $taxAmount,
            'line_total' => $lineTotal,
            'base_amount' => $baseAmount,
        ];
    }

    /**
     * Hitung kontribusi header untuk baris legacy (tanpa tax_rule_id) saat dokumen memuat
     * campuran baris ber-aturan dan baris manual.
     *
     * @return array{subtotal_contribution: string, discount_amount: string, tax_amount: string, line_total: string}
     */
    public function summarizeLegacyLine(
        string|int|float $quantity,
        string|int|float $unitPrice,
        string|int|float $discountPercent,
        string|int|float $lineTotal,
    ): array {
        $gross = $this->lineGross($quantity, $unitPrice);
        $discount = $this->lineDiscount($gross, $discountPercent);
        $net = bcsub($gross, $discount, 2);
        $roundedLineTotal = $this->normalizeMoney($lineTotal);
        $tax = bcsub($roundedLineTotal, $net, 2);

        if (bccomp($tax, '0', 2) < 0) {
            $tax = '0.00';
        }

        return [
            'subtotal_contribution' => $gross,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'line_total' => $roundedLineTotal,
        ];
    }

    /**
     * Total header berbasis BCMath dengan invarian subtotal - discount + tax = grand_total.
     *
     * @param  list<array{subtotal_contribution: string, discount_amount: string, tax_amount: string, line_total: string}>  $summaries
     * @return array{subtotal: string, discount_amount: string, tax_amount: string, grand_total: string}
     */
    public function sumHeaderTotals(array $summaries): array
    {
        $subtotal = '0.00';
        $discount = '0.00';
        $tax = '0.00';
        $grandTotal = '0.00';

        foreach ($summaries as $summary) {
            $subtotal = bcadd($subtotal, $summary['subtotal_contribution'], 2);
            $discount = bcadd($discount, $summary['discount_amount'], 2);
            $tax = bcadd($tax, $summary['tax_amount'], 2);
            $grandTotal = bcadd($grandTotal, $summary['line_total'], 2);
        }

        $balance = bcsub(bcadd(bcsub($grandTotal, $subtotal, 2), $discount, 2), $tax, 2);

        if (bccomp($balance, '0', 2) !== 0) {
            $taxAfter = bcadd($tax, $balance, 2);
            $discountAfter = bcsub($discount, $balance, 2);

            if (bccomp($tax, '0', 2) > 0 && bccomp($taxAfter, '0', 2) >= 0) {
                $tax = $taxAfter;
            } elseif (bccomp($discount, '0', 2) > 0 && bccomp($discountAfter, '0', 2) >= 0) {
                $discount = $discountAfter;
            } else {
                $subtotal = bcsub(bcadd($grandTotal, $discount, 2), $tax, 2);
            }
        }

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'grand_total' => $grandTotal,
        ];
    }

    /**
     * Memisahkan nilai dasar komersial dan pajak untuk item tagihan pemasok yang memiliki
     * `tax_rule_id` tetapi belum mempunyai baris `tax_document_lines`.
     *
     * @return array{tax_rule: TaxRule, base_amount: string, tax_amount: string, is_creditable_input_vat: bool}|null
     */
    public function splitBillItem(SupplierBillItem $item): ?array
    {
        if ($item->tax_rule_id === null) {
            return null;
        }

        $taxRule = $item->relationLoaded('taxRule')
            ? $item->taxRule
            : $item->taxRule()->first();

        if (! $taxRule instanceof TaxRule) {
            return null;
        }

        $lineTotal = $this->normalizeMoney((string) $item->line_total);

        if ($item->tax_amount !== null) {
            $taxAmount = $this->normalizeMoney((string) $item->tax_amount);
            $baseAmount = bcsub($lineTotal, $taxAmount, 2);

            if (bccomp($baseAmount, '0', 2) < 0) {
                $baseAmount = '0.00';
            }
        } else {
            $calculated = $this->calculate(
                $item->quantity,
                $item->unit_price,
                $item->discount_percent,
                $taxRule,
                $item->dpp_multiplier_snapshot !== null ? (string) $item->dpp_multiplier_snapshot : null,
            );
            $baseAmount = $calculated['base_amount'];
            $taxAmount = $calculated['tax_amount'];
        }

        $isCreditableInputVat = $taxRule->tax_type === self::INPUT_VAT_TYPE
            && ! $taxRule->is_withholding
            && $taxRule->is_creditable;

        return [
            'tax_rule' => $taxRule,
            'base_amount' => $baseAmount,
            'tax_amount' => $taxAmount,
            'is_creditable_input_vat' => $isCreditableInputVat,
        ];
    }

    private function ruleWithMultiplier(TaxRule $taxRule, ?string $dppMultiplierOverride): TaxRule
    {
        if ($dppMultiplierOverride === null || $dppMultiplierOverride === '') {
            return $taxRule;
        }

        $normalized = BcMath::normalizeDecimalString($dppMultiplierOverride);

        if ($normalized === null) {
            return $taxRule;
        }

        $copy = clone $taxRule;
        $copy->dpp_multiplier = bcadd($normalized, '0', 8);

        return $copy;
    }

    private function lineGross(string|int|float $quantity, string|int|float $unitPrice): string
    {
        $qty = BcMath::normalizeDecimalString($quantity) ?? '0';
        $price = BcMath::normalizeDecimalString($unitPrice) ?? '0';

        return BcMath::round(bcmul($qty, $price, 8), 2);
    }

    private function lineDiscount(string $gross, string|int|float $discountPercent): string
    {
        $pct = BcMath::normalizeDecimalString($discountPercent) ?? '0';

        return BcMath::round(bcdiv(bcmul($gross, $pct, 8), '100', 8), 2);
    }

    private function normalizeMoney(string|int|float $value): string
    {
        $normalized = BcMath::normalizeDecimalString($value) ?? '0';

        return BcMath::round($normalized, 2);
    }

    private function formatMoney(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}

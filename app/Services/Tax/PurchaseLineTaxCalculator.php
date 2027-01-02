<?php

namespace App\Services\Tax;

use App\Models\SupplierBillItem;
use App\Models\TaxRule;

/**
 * Perhitungan snapshot aturan pajak untuk baris pembelian (PO & tagihan pemasok, #2272).
 *
 * Rumus generik diwarisi dari {@see LineTaxSnapshotCalculator} agar dipakai bersama faktur pelanggan.
 */
class PurchaseLineTaxCalculator extends LineTaxSnapshotCalculator
{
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
}

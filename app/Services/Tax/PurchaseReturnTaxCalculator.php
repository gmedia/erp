<?php

namespace App\Services\Tax;

use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Support\Accounting\BcMath;

/**
 * DPP dan PPN barang yang diretur ke pemasok, dihitung dari baris tagihannya (#1948, #2252, #2312).
 *
 * Satu sumber untuk pembuatan nota retur pembelian dan berkas ekspor Retur PM, supaya keduanya selalu sama.
 * Jumlah di tagihan, penerimaan barang, dan retur sama-sama memakai satuan dokumen, jadi tidak ada konversi satuan.
 * Baris dengan snapshot aturan pajak memakai `dpp_multiplier_snapshot` dan `tax_percent` dari tagihan;
 * baris lama tanpa snapshot tetap memakai konversi `vat_rate_conversion` templat Retur PM.
 *
 * @phpstan-type ReturnAmounts array{unit_price: string, discount: string, tax_base: string, other_tax_base: string, uses_other_tax_base: bool, vat: string}
 */
class PurchaseReturnTaxCalculator
{
    public function isTaxed(SupplierBillItem $item): bool
    {
        if (bccomp((string) $item->tax_percent, '0', 2) === 1) {
            return true;
        }

        return $item->tax_rule_id !== null
            && $item->tax_amount !== null
            && bccomp((string) $item->tax_amount, '0', 2) === 1;
    }

    /**
     * Jumlah yang diretur per baris tagihan pemasok. Kosong bila ada barang yang tidak dapat dipastikan
     * barisnya di faktur asal, atau jumlahnya melebihi faktur itu.
     *
     * @return array<int, string> id baris tagihan => jumlah diretur
     */
    public function returnedQuantities(?SupplierBill $bill, ?SupplierReturn $return): array
    {
        if ($bill === null || $return === null || $return->status !== 'confirmed') {
            return [];
        }

        $quantities = [];

        foreach ($return->items as $returnedItem) {
            $matches = $bill->items->filter(
                fn (SupplierBillItem $item): bool => $this->isSameGoods($item, $returnedItem),
            );
            $item = $matches->first();

            if ($item === null || $matches->count() > 1) {
                return [];
            }

            if (! $this->isTaxed($item)) {
                continue;
            }

            $quantity = bcadd($quantities[$item->id] ?? '0', (string) $returnedItem->quantity_returned, 2);

            if (bccomp($quantity, (string) $item->quantity, 2) === 1) {
                return [];
            }

            $quantities[$item->id] = $quantity;
        }

        return $quantities;
    }

    /**
     * Nilai rupiah satu baris tagihan untuk jumlah tertentu, masing-masing dua desimal.
     *
     * @param  array<string, mixed>  $conversion  `vat_rate_conversion` templat; kosong bila tanpa DPP nilai lain
     * @return ReturnAmounts
     */
    public function amounts(SupplierBillItem $item, string $quantity, string $exchangeRate, array $conversion): array
    {
        $unitPrice = BcMath::round(bcmul((string) $item->unit_price, $exchangeRate, 8), 2);
        $gross = BcMath::round(bcmul($quantity, $unitPrice, 4), 2);
        $discount = $this->percentOf($gross, (string) $item->discount_percent);
        $taxBase = bcsub($gross, $discount, 2);

        if ($item->dpp_multiplier_snapshot !== null) {
            $multiplier = (string) $item->dpp_multiplier_snapshot;
            $usesOtherTaxBase = bccomp($multiplier, '1', 8) !== 0;
            $otherTaxBase = BcMath::round(bcmul($taxBase, $multiplier, 8), 2);
            $vat = $this->percentOf($otherTaxBase, (string) $item->tax_percent);
        } else {
            $usesOtherTaxBase = $conversion !== []
                && bccomp((string) $item->tax_percent, (string) $conversion['from_rate'], 2) === 0;
            $otherTaxBase = $usesOtherTaxBase
                ? bcdiv(bcmul($taxBase, (string) $conversion['dpp_numerator'], 4), (string) $conversion['dpp_denominator'], 8)
                : $taxBase;
            $vat = $this->percentOf($taxBase, (string) $item->tax_percent);
        }

        return [
            'unit_price' => $unitPrice,
            'discount' => $discount,
            'tax_base' => $taxBase,
            'other_tax_base' => BcMath::round($otherTaxBase, 2),
            'uses_other_tax_base' => $usesOtherTaxBase,
            'vat' => $vat,
        ];
    }

    /**
     * Tagihan menunjuk baris penerimaan barang, atau baris pesanan pembelian bila ditagih langsung dari PO.
     */
    private function isSameGoods(SupplierBillItem $item, SupplierReturnItem $returnedItem): bool
    {
        if ($item->goods_receipt_item_id !== null) {
            return (int) $item->goods_receipt_item_id === (int) $returnedItem->goods_receipt_item_id;
        }

        return $item->purchase_order_item_id !== null
            && (int) $item->purchase_order_item_id === (int) $returnedItem->goodsReceiptItem->purchase_order_item_id;
    }

    private function percentOf(string $amount, string $percent): string
    {
        return BcMath::round(bcdiv(bcmul($amount, $percent, 4), '100', 6), 2);
    }
}

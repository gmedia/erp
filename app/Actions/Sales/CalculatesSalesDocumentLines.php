<?php

namespace App\Actions\Sales;

use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Models\Product;
use App\Models\TaxRule;
use App\Services\Tax\TaxRuleLookupService;
use Illuminate\Support\Carbon;

/**
 * Kalkulasi baris dokumen penjualan (penawaran & pesanan) yang dipakai bersama.
 *
 * Satu sumber rumus agar penawaran dan pesanan tidak menyimpang (SonarCloud duplikasi):
 * - Basis komersial: quantity x unit_price, dikurangi diskon baris (bcmath, skala 2).
 * - Pajak: aturan PPN penjualan (non-withholding) yang berlaku pada tanggal dokumen.
 *   Tarif dan DPP multiplier diambil dari baris `tax_rules`, tidak pernah dari konstanta kode.
 *
 * Tidak menyentuh persistensi. Pemanggil bertanggung jawab menyimpan hasilnya.
 */
class CalculatesSalesDocumentLines
{
    private const PURCHASE_TAX_TYPE = 'ppn_input';

    private const PRICE_SOURCE_PRICE_LIST = 'price_list';

    private const PRICE_SOURCE_MANUAL_OVERRIDE = 'manual_override';

    public function __construct(
        private readonly TaxRuleLookupService $taxRules,
        private readonly ResolveProductPriceAction $prices,
    ) {}

    /**
     * Harga satuan baris dokumen penjualan (penawaran & pesanan). Satu aturan untuk keduanya:
     * - `unit_price` eksplisit dipakai apa adanya; bila `price_source = price_list` tanpa flag pajak
     *   eksplisit, flag inklusif diambil dari price list secara otoritatif (hindari pajak ganda / terlewat).
     * - Tanpa `unit_price` dan dengan produk, harga dari ResolveProductPriceAction.
     * - Tanpa produk dan tanpa harga, harga 0 (manual).
     * - `$quantity` dan harga hasil memakai satuan dokumen; `$conversionFactor` = isi satuan itu dalam satuan stok.
     *
     * @param  array<string, mixed>  $row
     * @return array{unit_price: string, price_source: string, is_tax_inclusive: bool}
     */
    public function resolveUnitPrice(array $row, ?Product $product, ?int $customerCategoryId, ?int $branchId, Carbon $date, string $quantity, string $conversionFactor = '1'): array
    {
        $priceSource = $row['price_source'] ?? null;
        $explicitInclusive = array_key_exists('is_tax_inclusive', $row) ? (bool) $row['is_tax_inclusive'] : null;

        if (isset($row['unit_price']) && $row['unit_price'] !== '') {
            if ($explicitInclusive === null && $product !== null && $priceSource === self::PRICE_SOURCE_PRICE_LIST) {
                $explicitInclusive = (bool) $this->prices->execute(
                    product: $product,
                    customerCategoryId: $customerCategoryId,
                    branchId: $branchId,
                    transactionDate: $date,
                    quantity: $quantity,
                    conversionFactor: $conversionFactor,
                )['is_tax_inclusive'];
            }

            return [
                'unit_price' => (string) $row['unit_price'],
                'price_source' => $priceSource ?? self::PRICE_SOURCE_MANUAL_OVERRIDE,
                'is_tax_inclusive' => $explicitInclusive ?? false,
            ];
        }

        if ($product === null) {
            return [
                'unit_price' => '0',
                'price_source' => self::PRICE_SOURCE_MANUAL_OVERRIDE,
                'is_tax_inclusive' => $explicitInclusive ?? false,
            ];
        }

        $resolved = $this->prices->execute(
            product: $product,
            customerCategoryId: $customerCategoryId,
            branchId: $branchId,
            transactionDate: $date,
            quantity: $quantity,
            conversionFactor: $conversionFactor,
        );

        return [
            'unit_price' => $resolved['unit_price'],
            'price_source' => $resolved['price_source'],
            'is_tax_inclusive' => $resolved['is_tax_inclusive'],
        ];
    }

    /**
     * Rumus pajak (DPP Nilai Lain memakai `dpp_multiplier`, mis. 11/12 = 0.91666667):
     * - Eksklusif: DPP = base * m; pajak = DPP * rate / 100; total = base + pajak.
     * - Inklusif:  tarif efektif = rate * m; pajak = base * efektif / (100 + efektif); total = base.
     *
     * Harga dari price list berstatus is_tax_inclusive diperlakukan inklusif (hindari pajak ganda).
     *
     * @param  array<string, mixed>  $row
     * @param  array{unit_price: string, price_source: string, is_tax_inclusive: bool}  $resolved
     * @return array{
     *     gross: string, discount: string, tax_amount: string, line_total: string,
     *     tax_rule_id: int|null, tax_percent: string, is_tax_inclusive: bool
     * }
     */
    public function calculateLine(array $row, array $resolved, string $quantity, Carbon $date): array
    {
        $gross = bcmul($quantity, $resolved['unit_price'], 2);
        $discountPercent = (string) ($row['discount_percent'] ?? '0');
        $discount = bcdiv(bcmul($gross, $discountPercent, 4), '100', 2);
        $base = bcsub($gross, $discount, 2);

        $rule = $this->resolveTaxRule($row, $date);
        $ratePercent = $rule !== null ? (string) $rule->rate_percent : '0';
        $multiplier = $rule !== null ? (string) $rule->dpp_multiplier : '1';
        $isInclusive = $rule !== null && ((bool) $rule->is_inclusive || $resolved['is_tax_inclusive']);

        if ($isInclusive) {
            $effectiveRate = bcmul($ratePercent, $multiplier, 8);
            $tax = bcdiv(bcmul($base, $effectiveRate, 4), bcadd('100', $effectiveRate, 8), 2);
            $lineTotal = $base;
        } else {
            // DPP dijaga presisi 8 digit (tidak dipotong 2 digit) agar pajak akhir tidak bergeser 1 sen.
            $dpp = bcmul($base, $multiplier, 8);
            $tax = bcdiv(bcmul($dpp, $ratePercent, 8), '100', 2);
            $lineTotal = bcadd($base, $tax, 2);
        }

        return [
            'gross' => $gross,
            'discount' => $discount,
            'tax_amount' => $tax,
            'line_total' => $lineTotal,
            'tax_rule_id' => $rule?->id,
            'tax_percent' => $ratePercent,
            'is_tax_inclusive' => $isInclusive,
        ];
    }

    /**
     * Aturan PPN penjualan (non-withholding, bukan `ppn_input`) yang berlaku pada tanggal dokumen.
     * Aturan PPh (withholding) dan PPN masukan (pembelian) tidak pernah ikut menambah `line_total`
     * penjualan. `tax_rule_id` eksplisit diutamakan bila memenuhi syarat; selain itu dipilih
     * `ppn_output` pertama. Selaras dengan `ConfirmSalesOrderAction::salesVatRules()`.
     */
    public function resolveTaxRule(array $row, Carbon $date): ?TaxRule
    {
        $taxGroupId = $row['tax_group_id'] ?? null;

        if ($taxGroupId === null) {
            return null;
        }

        $rules = $this->taxRules->activeRulesFor((int) $taxGroupId, $date)
            ->reject(fn (TaxRule $rule): bool => $rule->is_withholding || $rule->tax_type === self::PURCHASE_TAX_TYPE)
            ->sortBy(fn (TaxRule $rule): int => $rule->tax_type === 'ppn_output' ? 0 : 1)
            ->values();

        if (isset($row['tax_rule_id'])) {
            $explicit = $rules->firstWhere('id', (int) $row['tax_rule_id']);

            if ($explicit !== null) {
                return $explicit;
            }
        }

        return $rules->first();
    }
}

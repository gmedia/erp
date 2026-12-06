<?php

namespace App\Actions\Sales;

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
    public function __construct(
        private readonly TaxRuleLookupService $taxRules,
    ) {}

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
     * Aturan PPN penjualan (non-withholding) yang berlaku pada tanggal dokumen. Aturan PPh
     * (withholding) tidak pernah ikut menambah `line_total`. `tax_rule_id` eksplisit diutamakan
     * bila memenuhi syarat; selain itu dipilih `ppn_output` pertama.
     */
    public function resolveTaxRule(array $row, Carbon $date): ?TaxRule
    {
        $taxGroupId = $row['tax_group_id'] ?? null;

        if ($taxGroupId === null) {
            return null;
        }

        $rules = $this->taxRules->activeRulesFor((int) $taxGroupId, $date)
            ->reject(fn (TaxRule $rule): bool => $rule->is_withholding)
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

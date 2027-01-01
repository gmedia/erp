<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\Account;
use App\Models\ManagementPerformanceMeasure;
use App\Services\Accounting\Psak118IncomeStatementBuilder;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Collection;

/**
 * Menghitung rekonsiliasi Ukuran Kinerja Tetapan Manajemen (UKTM / MPM) ke subtotal PSAK 118 memakai BCMath.
 *
 * Seluruh nilai mengikuti konvensi pengaruh laba PSAK 118 (kredit - debit: pendapatan positif, beban negatif):
 * `add` menambahkan pengaruh laba akun tersebut, `subtract` membalik/mengeluarkan pengaruh labanya.
 * Persamaan yang selalu berlaku: `mpm_amount = base_amount + sum(signed_amount)`.
 */
final class Psak118MpmReconciler
{
    private const SCALE = 2;

    /**
     * @param  Collection<int, ManagementPerformanceMeasure>  $measures
     * @param  array<string, string>  $decimalTotals  Subtotal presisi BCMath dari Psak118IncomeStatementBuilder::buildDetailed()
     * @param  Collection<int, Account>  $currentAccounts
     * @param  Collection<int, Account>  $comparisonAccounts
     * @return list<array{
     *     id: int,
     *     ulid: string,
     *     code: string,
     *     name: string,
     *     description: ?string,
     *     base_subtotal: string,
     *     base_amount: string,
     *     comparison_base_amount: string,
     *     change_base_amount: string,
     *     change_percentage_base_amount: float,
     *     adjustments_total: string,
     *     comparison_adjustments_total: string,
     *     change_adjustments_total: string,
     *     change_percentage_adjustments_total: float,
     *     mpm_amount: string,
     *     comparison_mpm_amount: string,
     *     change_mpm_amount: string,
     *     change_percentage_mpm_amount: float,
     *     adjustments: list<array{
     *         label: string,
     *         sign: string,
     *         account_codes: list<string>,
     *         raw_amount: string,
     *         comparison_raw_amount: string,
     *         signed_amount: string,
     *         comparison_signed_amount: string,
     *         change_signed_amount: string,
     *         change_percentage_signed_amount: float
     *     }>
     * }>
     */
    public function reconcile(
        Collection $measures,
        array $decimalTotals,
        Collection $currentAccounts,
        Collection $comparisonAccounts,
    ): array {
        if ($measures->isEmpty()) {
            return [];
        }

        $currentByCode = $this->profitEffectsByCode($currentAccounts);
        $comparisonByCode = $this->profitEffectsByCode($comparisonAccounts);
        $result = [];

        foreach ($measures as $measure) {
            $baseSubtotal = $measure->base_subtotal;
            $baseAmount = $this->normalize($decimalTotals[$baseSubtotal] ?? '0.00');
            $comparisonBaseAmount = $this->normalize($decimalTotals["comparison_{$baseSubtotal}"] ?? '0.00');
            $changeBaseAmount = $this->normalize(bcsub($baseAmount, $comparisonBaseAmount, self::SCALE));

            $adjustmentsTotal = '0.00';
            $comparisonAdjustmentsTotal = '0.00';
            $reconciledAdjustments = [];

            foreach ($measure->adjustments as $item) {
                $codes = $this->uniqueCodes($item['account_codes']);
                $sign = $item['sign'] === ManagementPerformanceMeasure::SIGN_SUBTRACT
                    ? ManagementPerformanceMeasure::SIGN_SUBTRACT
                    : ManagementPerformanceMeasure::SIGN_ADD;

                $rawAmount = $this->sumCodes($currentByCode, $codes);
                $comparisonRawAmount = $this->sumCodes($comparisonByCode, $codes);
                $signedAmount = $this->applySign($rawAmount, $sign);
                $comparisonSignedAmount = $this->applySign($comparisonRawAmount, $sign);
                $changeSignedAmount = $this->normalize(bcsub($signedAmount, $comparisonSignedAmount, self::SCALE));

                $adjustmentsTotal = $this->normalize(bcadd($adjustmentsTotal, $signedAmount, self::SCALE));
                $comparisonAdjustmentsTotal = $this->normalize(bcadd($comparisonAdjustmentsTotal, $comparisonSignedAmount, self::SCALE));

                $reconciledAdjustments[] = [
                    'label' => (string) $item['label'],
                    'sign' => $sign,
                    'account_codes' => $codes,
                    'raw_amount' => $rawAmount,
                    'comparison_raw_amount' => $comparisonRawAmount,
                    'signed_amount' => $signedAmount,
                    'comparison_signed_amount' => $comparisonSignedAmount,
                    'change_signed_amount' => $changeSignedAmount,
                    'change_percentage_signed_amount' => $this->changePercentage($changeSignedAmount, $comparisonSignedAmount),
                ];
            }

            $mpmAmount = $this->normalize(bcadd($baseAmount, $adjustmentsTotal, self::SCALE));
            $comparisonMpmAmount = $this->normalize(bcadd($comparisonBaseAmount, $comparisonAdjustmentsTotal, self::SCALE));
            $changeMpmAmount = $this->normalize(bcsub($mpmAmount, $comparisonMpmAmount, self::SCALE));
            $changeAdjustmentsTotal = $this->normalize(bcsub($adjustmentsTotal, $comparisonAdjustmentsTotal, self::SCALE));

            $result[] = [
                'id' => $measure->id,
                'ulid' => $measure->ulid,
                'code' => $measure->code,
                'name' => $measure->name,
                'description' => $measure->description,
                'base_subtotal' => $baseSubtotal,
                'base_amount' => $baseAmount,
                'comparison_base_amount' => $comparisonBaseAmount,
                'change_base_amount' => $changeBaseAmount,
                'change_percentage_base_amount' => $this->changePercentage($changeBaseAmount, $comparisonBaseAmount),
                'adjustments_total' => $adjustmentsTotal,
                'comparison_adjustments_total' => $comparisonAdjustmentsTotal,
                'change_adjustments_total' => $changeAdjustmentsTotal,
                'change_percentage_adjustments_total' => $this->changePercentage($changeAdjustmentsTotal, $comparisonAdjustmentsTotal),
                'mpm_amount' => $mpmAmount,
                'comparison_mpm_amount' => $comparisonMpmAmount,
                'change_mpm_amount' => $changeMpmAmount,
                'change_percentage_mpm_amount' => $this->changePercentage($changeMpmAmount, $comparisonMpmAmount),
                'adjustments' => $reconciledAdjustments,
            ];
        }

        return $result;
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return array<string, string>
     */
    private function profitEffectsByCode(Collection $accounts): array
    {
        $byCode = [];

        foreach ($accounts as $account) {
            $effect = Psak118IncomeStatementBuilder::profitEffect($account);
            $byCode[$account->code] = $this->normalize(
                bcadd($byCode[$account->code] ?? '0.00', $effect, self::SCALE),
            );
        }

        return $byCode;
    }

    /**
     * @param  list<string>  $rawCodes
     * @return list<string>
     */
    private function uniqueCodes(array $rawCodes): array
    {
        $seen = [];
        $result = [];

        foreach ($rawCodes as $rawCode) {
            $code = trim((string) $rawCode);

            if ($code !== '' && ! isset($seen[$code])) {
                $seen[$code] = true;
                $result[] = $code;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, string>  $byCode
     * @param  list<string>  $codes
     */
    private function sumCodes(array $byCode, array $codes): string
    {
        $sum = '0.00';

        foreach ($codes as $code) {
            if (isset($byCode[$code])) {
                $sum = bcadd($sum, $byCode[$code], self::SCALE);
            }
        }

        return $this->normalize($sum);
    }

    private function applySign(string $amount, string $sign): string
    {
        if ($sign === ManagementPerformanceMeasure::SIGN_SUBTRACT) {
            return $this->normalize(bcmul($amount, '-1', self::SCALE));
        }

        return $this->normalize($amount);
    }

    private function changePercentage(string $change, string $comparison): float
    {
        if (bccomp($comparison, '0', self::SCALE) === 0) {
            return 0.0;
        }

        $absolute = ltrim($comparison, '-');

        return (float) BcMath::round(bcmul(bcdiv($change, $absolute, 6), '100', 6), 1);
    }

    private function normalize(string $amount): string
    {
        $normalized = BcMath::normalizeDecimalString($amount) ?? '0.00';
        $scaled = bcadd($normalized, '0', self::SCALE);

        return bccomp($scaled, '0', self::SCALE) === 0 ? '0.00' : $scaled;
    }
}

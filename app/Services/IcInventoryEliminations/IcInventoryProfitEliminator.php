<?php

namespace App\Services\IcInventoryEliminations;

use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\IntercompanyInventoryLotLedger;
use App\Services\Consolidation\ConsolidationGroupResolver;
use App\Services\Consolidation\ConsolidationMath;
use Illuminate\Support\Carbon;

/**
 * Mesin eliminasi laba persediaan antar perusahaan belum terealisasi (PSAK 65 / IFRS 10, T9A-PR4, #1681).
 *
 * Murni BCMath. Untuk setiap lot dalam perimeter konsolidasi penuh:
 * - Laba belum terealisasi = biaya persediaan pembeli dalam mata uang pelaporan dikurangi biaya penjual.
 * - Arah downstream (penjual = induk): seluruh laba milik pengendali (NCI 0).
 * - Arah upstream/lateral: bagian NCI = laba x porsi NCI penjual.
 * - Transfer tahun berjalan: Dr 51950 / Cr 11300 (laba belum terealisasi mengurangi laba konsolidasi);
 *   porsi NCI dikembalikan lewat `total_nci_net_income_deduction` dan `total_nci_equity_deduction`.
 * - Transfer tahun sebelumnya (carryover): Dr 32000 / Cr 11300 untuk porsi pengendali dan
 *   Dr 34000 / Cr 11300 untuk porsi NCI, sehingga NCI equity turun tanpa mengubah NCI laba berjalan.
 */
class IcInventoryProfitEliminator
{
    public const ELIMINATION_TYPE = 'auto_ic_unrealized_inventory';

    public const DIRECTION_DOWNSTREAM = 'downstream';

    public const DIRECTION_UPSTREAM = 'upstream';

    public const DIRECTION_LATERAL = 'lateral';

    public const DEFAULT_CLOSING_RATE = '1.000000';

    /**
     * @param  array<int|string, mixed>  $rateSnapshots
     * @return array{
     *     lots: list<array<string, mixed>>,
     *     eliminations: list<array<string, mixed>>,
     *     total_unrealized_profit: string,
     *     total_nci_net_income_deduction: string,
     *     total_nci_equity_deduction: string
     * }
     */
    public function evaluate(int $parentCompanyId, FiscalYear $fiscalYear, string $asOfDate, array $rateSnapshots = []): array
    {
        $asOf = Carbon::parse($asOfDate)->toDateString();
        $fiscalYearStart = $fiscalYear->start_date->toDateString();
        $perimeter = $this->perimeter($parentCompanyId, $asOf);
        $closingRates = $this->closingRates($rateSnapshots);

        $lots = IntercompanyInventoryLotLedger::query()
            ->where('parent_company_id', $parentCompanyId)
            ->whereDate('transfer_date', '<=', $asOf)
            ->where('quantity_on_hand', '>', 0)
            ->orderBy('transfer_date')
            ->orderBy('id')
            ->get();

        $breakdowns = [];
        $eliminations = [];
        $totalUnrealizedProfit = '0.00';
        $totalNciNetIncomeDeduction = '0.00';
        $totalNciEquityDeduction = '0.00';

        foreach ($lots as $lot) {
            $sellerId = (int) $lot->seller_company_id;
            $buyerId = (int) $lot->buyer_company_id;

            if (! isset($perimeter[$sellerId], $perimeter[$buyerId])) {
                continue;
            }

            $sellerRate = $closingRates[$sellerId] ?? self::DEFAULT_CLOSING_RATE;
            $buyerRate = $closingRates[$buyerId] ?? self::DEFAULT_CLOSING_RATE;
            $quantity = (string) $lot->quantity_on_hand;

            $sellerCostRep = $this->reportingCost($quantity, (string) $lot->seller_unit_cost_functional, $sellerRate);
            $buyerCostRep = $this->reportingCost($quantity, (string) $lot->buyer_unit_cost_functional, $buyerRate);
            $rawProfit = ConsolidationMath::sub($buyerCostRep, $sellerCostRep);
            $unrealizedProfit = ConsolidationMath::isPositive($rawProfit) ? $rawProfit : '0.00';

            $direction = $sellerId === $parentCompanyId
                ? self::DIRECTION_DOWNSTREAM
                : ($buyerId === $parentCompanyId ? self::DIRECTION_UPSTREAM : self::DIRECTION_LATERAL);
            $sellerNciRatio = (string) $perimeter[$sellerId]['nci_ratio'];
            $nciShare = $direction === self::DIRECTION_DOWNSTREAM
                ? '0.00'
                : ConsolidationMath::mul($unrealizedProfit, $sellerNciRatio);
            $controllingShare = ConsolidationMath::sub($unrealizedProfit, $nciShare);
            $transferDate = $lot->transfer_date->toDateString();
            $isCurrentYear = $transferDate >= $fiscalYearStart;

            $breakdowns[] = [
                'id' => (int) $lot->id,
                'ulid' => $lot->ulid,
                'parent_company_id' => (int) $lot->parent_company_id,
                'lot_code' => $lot->lot_code,
                'transfer_reference' => $lot->transfer_reference,
                'transfer_date' => $transferDate,
                'product_id' => (int) $lot->product_id,
                'seller_company_id' => $sellerId,
                'buyer_company_id' => $buyerId,
                'quantity_transferred' => (string) $lot->quantity_transferred,
                'quantity_on_hand' => $quantity,
                'seller_unit_cost_functional' => (string) $lot->seller_unit_cost_functional,
                'buyer_unit_cost_functional' => (string) $lot->buyer_unit_cost_functional,
                'seller_closing_rate' => $sellerRate,
                'buyer_closing_rate' => $buyerRate,
                'seller_cost_rep' => $sellerCostRep,
                'buyer_cost_rep' => $buyerCostRep,
                'unrealized_profit' => $unrealizedProfit,
                'direction' => $direction,
                'seller_nci_ratio' => $sellerNciRatio,
                'nci_ratio' => $sellerNciRatio,
                'nci_share' => $nciShare,
                'controlling_share' => $controllingShare,
                'is_current_year' => $isCurrentYear,
                'is_prior_year' => ! $isCurrentYear,
            ];

            $totalUnrealizedProfit = ConsolidationMath::add($totalUnrealizedProfit, $unrealizedProfit);

            if (! ConsolidationMath::isPositive($unrealizedProfit)) {
                continue;
            }

            if ($isCurrentYear) {
                $eliminations[] = [
                    'elimination_type' => self::ELIMINATION_TYPE,
                    'source_company_id' => $sellerId,
                    'target_company_id' => $buyerId,
                    'debit_account_code' => '51950',
                    'credit_account_code' => '11300',
                    'amount' => $unrealizedProfit,
                    'description' => "Eliminate unrealized intercompany inventory profit ({$direction}) for lot {$lot->lot_code} / {$lot->transfer_reference}",
                    'is_automatic' => true,
                ];

                $totalNciNetIncomeDeduction = ConsolidationMath::add($totalNciNetIncomeDeduction, $nciShare);
                $totalNciEquityDeduction = ConsolidationMath::add($totalNciEquityDeduction, $nciShare);

                continue;
            }

            if (ConsolidationMath::isPositive($controllingShare)) {
                $eliminations[] = [
                    'elimination_type' => self::ELIMINATION_TYPE,
                    'source_company_id' => $sellerId,
                    'target_company_id' => $buyerId,
                    'debit_account_code' => '32000',
                    'credit_account_code' => '11300',
                    'amount' => $controllingShare,
                    'description' => "Eliminate prior-year unrealized intercompany inventory profit (controlling) for lot {$lot->lot_code} / {$lot->transfer_reference}",
                    'is_automatic' => true,
                ];
            }

            if (ConsolidationMath::isPositive($nciShare)) {
                $eliminations[] = [
                    'elimination_type' => self::ELIMINATION_TYPE,
                    'source_company_id' => $sellerId,
                    'target_company_id' => $buyerId,
                    'debit_account_code' => '34000',
                    'credit_account_code' => '11300',
                    'amount' => $nciShare,
                    'description' => "Eliminate prior-year unrealized intercompany inventory profit (NCI) for lot {$lot->lot_code} / {$lot->transfer_reference}",
                    'is_automatic' => true,
                ];
            }
        }

        return [
            'lots' => $breakdowns,
            'eliminations' => $eliminations,
            'total_unrealized_profit' => $totalUnrealizedProfit,
            'total_nci_net_income_deduction' => $totalNciNetIncomeDeduction,
            'total_nci_equity_deduction' => $totalNciEquityDeduction,
        ];
    }

    /**
     * @return array<int, array{effective_ownership: string, consolidation_method: string, nci_ratio: string}>
     */
    private function perimeter(int $parentCompanyId, string $asOfDate): array
    {
        $perimeter = [
            $parentCompanyId => [
                'effective_ownership' => '100.0000',
                'consolidation_method' => Company::CONSOLIDATION_FULL,
                'nci_ratio' => '0.000000',
            ],
        ];

        $parent = Company::query()->find($parentCompanyId);

        if ($parent === null) {
            return $perimeter;
        }

        foreach ((new ConsolidationGroupResolver)->resolve($parent) as $entry) {
            $company = $entry['company'];
            $companyId = (int) $company->id;

            if ($companyId === $parentCompanyId) {
                continue;
            }

            $parentId = $company->parent_company_id !== null ? (int) $company->parent_company_id : null;

            if ($parentId === null || ! isset($perimeter[$parentId])) {
                continue;
            }

            if ($entry['method'] !== Company::CONSOLIDATION_FULL) {
                continue;
            }

            if ($company->acquisition_date !== null && $company->acquisition_date->toDateString() > $asOfDate) {
                continue;
            }

            $perimeter[$companyId] = [
                'effective_ownership' => (string) $entry['effective_ownership'],
                'consolidation_method' => (string) $entry['method'],
                'nci_ratio' => $this->nciRatio((string) $entry['effective_ownership']),
            ];
        }

        return $perimeter;
    }

    private function nciRatio(string $effectiveOwnership): string
    {
        $remaining = bcsub('100', bcadd($effectiveOwnership, '0', 4), ConsolidationMath::RATE_SCALE);

        if (bccomp($remaining, '0', ConsolidationMath::RATE_SCALE) <= 0) {
            return '0.000000';
        }

        return bcdiv($remaining, '100', ConsolidationMath::RATE_SCALE);
    }

    /**
     * @param  array<int|string, mixed>  $rateSnapshots
     * @return array<int, string>
     */
    private function closingRates(array $rateSnapshots): array
    {
        $rates = [];

        foreach ($rateSnapshots as $key => $snapshot) {
            if (! is_array($snapshot)) {
                continue;
            }

            $companyId = isset($snapshot['company_id'])
                ? (int) $snapshot['company_id']
                : (is_numeric($key) ? (int) $key : null);

            if ($companyId === null || $companyId <= 0) {
                continue;
            }

            $rate = $this->normalizeRate($snapshot['closing_rate'] ?? null);

            if ($rate !== null) {
                $rates[$companyId] = $rate;
            }
        }

        return $rates;
    }

    private function normalizeRate(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || preg_match('/\A\d+(\.\d+)?\z/', $trimmed) !== 1) {
            return null;
        }

        if (bccomp($trimmed, '0', ConsolidationMath::RATE_SCALE) <= 0) {
            return null;
        }

        return bcadd($trimmed, '0', ConsolidationMath::RATE_SCALE);
    }

    private function reportingCost(string $quantity, string $unitCost, string $closingRate): string
    {
        $quantityCost = bcmul($quantity, $unitCost, 12);
        $reporting = bcmul($quantityCost, $closingRate, 12);

        return ConsolidationMath::round($reporting, ConsolidationMath::MONEY_SCALE);
    }
}

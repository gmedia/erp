<?php

namespace App\Services\Manufacturing;

use App\Exceptions\ApiErrorException;
use App\Models\ProductionOrderOutput;
use App\Support\Accounting\BcMath;

/**
 * Alokasi biaya bersama (joint cost) multi-output (T9B-PR3, #1683), murni BCMath.
 *
 * - By-product dinilai NRV `max(0, estimated_selling_price - separable_further_cost)` sebagai kredit
 *   yang mengurangi pool biaya bersama.
 * - Sisa pool dialokasikan hanya ke output `primary`/`co_product` ber-yield > 0 dengan metode
 *   `nrv` (kuantitas x NRV per unit), `weight` (kuantitas x faktor bobot fisik), atau `fixed_percent`.
 * - Selisih pembulatan sen diserap output primary pertama ber-yield > 0 (fallback co-product dengan
 *   alokasi terbesar) agar jumlah `allocated_total_cost` seluruh output termasuk by-product tepat sama
 *   dengan pool biaya bersama sampai ke sen.
 */
class JointCostAllocationService
{
    private const PRIMARY_ROLES = ['primary', 'co_product'];

    /**
     * @param  iterable<int, array<string, mixed>|ProductionOrderOutput>  $outputs
     * @return list<array<string, mixed>>
     */
    public function allocate(string $totalJointPool, iterable $outputs): array
    {
        $pool = bcadd($totalJointPool, '0', 2);
        $rows = [];

        foreach ($outputs as $index => $output) {
            $rows[] = $this->normalizeRow($output, $index);
        }

        $totalYield = '0.0000';

        foreach ($rows as $row) {
            $totalYield = bcadd($totalYield, $row['actual_good_qty'], 4);
        }

        if (bccomp($totalYield, '0', 4) <= 0) {
            throw ApiErrorException::translated(422, 'manufacturing.zero_total_output_yield', 'manufacturing.zero_total_output_yield');
        }

        $byProductCredits = '0.00';

        foreach ($rows as $index => $row) {
            if ($row['output_role'] !== 'by_product' || bccomp($row['actual_good_qty'], '0', 4) <= 0) {
                continue;
            }

            $credit = BcMath::round(bcmul($row['actual_good_qty'], $this->netRealizableValue($row), 8), 2);
            $rows[$index]['by_product_credit'] = $credit;
            $rows[$index]['allocated_total_cost'] = $credit;
            $byProductCredits = bcadd($byProductCredits, $credit, 2);
        }

        if (bccomp($byProductCredits, $pool, 2) > 0) {
            throw ApiErrorException::translated(422, 'manufacturing.by_product_exceeds_joint_pool', 'manufacturing.by_product_exceeds_joint_pool');
        }

        $remainingPool = bcsub($pool, $byProductCredits, 2);
        $activeIndices = [];

        foreach ($rows as $index => $row) {
            if (in_array($row['output_role'], self::PRIMARY_ROLES, true)
                && bccomp($row['actual_good_qty'], '0', 4) > 0) {
                $activeIndices[] = $index;
            }
        }

        if (bccomp($remainingPool, '0', 2) > 0 && $activeIndices === []) {
            throw ApiErrorException::translated(422, 'manufacturing.zero_total_output_yield', 'manufacturing.zero_total_output_yield');
        }

        if ($activeIndices !== [] && bccomp($remainingPool, '0', 2) > 0) {
            $this->allocateRemaining($rows, $activeIndices, $remainingPool);
        }

        foreach ($rows as $index => $row) {
            $quantity = $row['actual_good_qty'];
            $rows[$index]['allocated_unit_cost'] = bccomp($quantity, '0', 4) > 0
                ? bcdiv($row['allocated_total_cost'], $quantity, 6)
                : '0.000000';
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<int>  $activeIndices
     */
    private function allocateRemaining(array &$rows, array $activeIndices, string $remainingPool): void
    {
        $fixedIndices = [];
        $fixedPercentSum = '0.0000';

        foreach ($activeIndices as $index) {
            if ($rows[$index]['allocation_method'] === 'fixed_percent') {
                $fixedIndices[] = $index;
                $fixedPercentSum = bcadd($fixedPercentSum, $rows[$index]['allocation_percent'] ?? '0.0000', 4);
            }
        }

        if ($fixedIndices !== []) {
            $diff = bcsub($fixedPercentSum, '100.0000', 4);

            if (bccomp($diff, '0.01', 4) > 0 || bccomp($diff, '-0.01', 4) < 0) {
                throw ApiErrorException::translated(422, 'manufacturing.invalid_output_allocation_sum', 'manufacturing.invalid_output_allocation_sum');
            }

            $allocatedFixed = '0.00';

            foreach ($fixedIndices as $index) {
                $percent = $rows[$index]['allocation_percent'] ?? '0.0000';
                $allocated = BcMath::round(bcdiv(bcmul($remainingPool, $percent, 8), '100', 8), 2);
                $rows[$index]['allocated_total_cost'] = $allocated;
                $allocatedFixed = bcadd($allocatedFixed, $allocated, 2);
            }

            $nonFixed = array_values(array_diff($activeIndices, $fixedIndices));

            if ($nonFixed !== []) {
                $remainder = bcsub($remainingPool, $allocatedFixed, 2);

                if (bccomp($remainder, '0', 2) > 0) {
                    $this->distributeByWeights($rows, $nonFixed, $remainder);
                }
            }

            $this->absorbResidual($rows, $activeIndices, $remainingPool);

            return;
        }

        $this->distributeByWeights($rows, $activeIndices, $remainingPool);
        $this->absorbResidual($rows, $activeIndices, $remainingPool);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<int>  $indices
     */
    private function distributeByWeights(array &$rows, array $indices, string $pool): void
    {
        $weights = [];
        $totalWeight = '0.00000000';

        foreach ($indices as $index) {
            $weight = $this->weightFor($rows[$index]);
            $weights[$index] = $weight;
            $totalWeight = bcadd($totalWeight, $weight, 8);
        }

        // Bila seluruh bobot nol (mis. semua harga jual NRV nol), fallback ke kuantitas agar pool tetap teralokasi.
        if (bccomp($totalWeight, '0', 8) <= 0) {
            $weights = [];
            $totalWeight = '0.00000000';

            foreach ($indices as $index) {
                $weight = $rows[$index]['actual_good_qty'];
                $weights[$index] = $weight;
                $totalWeight = bcadd($totalWeight, $weight, 8);
            }
        }

        if (bccomp($totalWeight, '0', 8) <= 0) {
            return;
        }

        foreach ($indices as $index) {
            $share = bcdiv(bcmul($pool, $weights[$index], 8), $totalWeight, 8);
            $rows[$index]['allocated_total_cost'] = BcMath::round($share, 2);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function weightFor(array $row): string
    {
        return match ($row['allocation_method']) {
            'weight' => bcmul($row['actual_good_qty'], $row['physical_weight_factor'], 8),
            'fixed_percent' => $row['allocation_percent'] ?? '0.0000',
            'by_product_credit' => '0.00000000',
            default => bcmul($row['actual_good_qty'], $this->netRealizableValue($row), 8),
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function netRealizableValue(array $row): string
    {
        $unitNrv = bcsub($row['estimated_selling_price'], $row['separable_further_cost'], 4);

        return bccomp($unitNrv, '0', 4) > 0 ? $unitNrv : '0.0000';
    }

    /**
     * Serap selisih pembulatan ke primary pertama ber-yield > 0; bila tidak ada, co-product
     * dengan alokasi terbesar.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<int>  $activeIndices
     */
    private function absorbResidual(array &$rows, array $activeIndices, string $pool): void
    {
        $allocated = '0.00';

        foreach ($activeIndices as $index) {
            $allocated = bcadd($allocated, $rows[$index]['allocated_total_cost'], 2);
        }

        $residual = bcsub($pool, $allocated, 2);

        if (bccomp($residual, '0', 2) === 0) {
            return;
        }

        $target = null;

        foreach ($activeIndices as $index) {
            if ($rows[$index]['output_role'] === 'primary') {
                $target = $index;

                break;
            }
        }

        if ($target === null) {
            $best = null;

            foreach ($activeIndices as $index) {
                if ($rows[$index]['output_role'] !== 'co_product') {
                    continue;
                }

                if ($best === null || bccomp($rows[$index]['allocated_total_cost'], $rows[$best]['allocated_total_cost'], 2) > 0) {
                    $best = $index;
                }
            }

            $target = $best ?? $activeIndices[0];
        }

        $rows[$target]['allocated_total_cost'] = bcadd($rows[$target]['allocated_total_cost'], $residual, 2);
    }

    /**
     * @param  array<string, mixed>|ProductionOrderOutput  $output
     * @return array<string, mixed>
     */
    private function normalizeRow(array|ProductionOrderOutput $output, int|string $index): array
    {
        if ($output instanceof ProductionOrderOutput) {
            $row = [
                'key' => $output->id ?? $index,
                'output_role' => (string) $output->output_role,
                'actual_good_qty' => (string) $output->actual_good_qty,
                'allocation_method' => (string) ($output->allocation_method ?: 'nrv'),
                'allocation_percent' => $output->allocation_percent !== null ? (string) $output->allocation_percent : null,
                'estimated_selling_price' => (string) $output->estimated_selling_price,
                'separable_further_cost' => (string) $output->separable_further_cost,
                'physical_weight_factor' => (string) $output->physical_weight_factor,
            ];
        } else {
            $row = [
                'key' => $output['key'] ?? $index,
                'output_role' => (string) ($output['output_role'] ?? 'primary'),
                'actual_good_qty' => (string) ($output['actual_good_qty'] ?? '0'),
                'allocation_method' => (string) ($output['allocation_method'] ?? 'nrv'),
                'allocation_percent' => isset($output['allocation_percent']) && $output['allocation_percent'] !== ''
                    ? (string) $output['allocation_percent']
                    : null,
                'estimated_selling_price' => (string) ($output['estimated_selling_price'] ?? '0'),
                'separable_further_cost' => (string) ($output['separable_further_cost'] ?? '0'),
                'physical_weight_factor' => (string) ($output['physical_weight_factor'] ?? '1'),
            ];
        }

        $row['actual_good_qty'] = bcadd($this->normalizeDecimal($row['actual_good_qty']), '0', 4);
        $row['estimated_selling_price'] = bcadd($this->normalizeDecimal($row['estimated_selling_price']), '0', 4);
        $row['separable_further_cost'] = bcadd($this->normalizeDecimal($row['separable_further_cost']), '0', 4);
        $row['physical_weight_factor'] = bcadd($this->normalizeDecimal($row['physical_weight_factor']), '0', 4);
        $row['allocation_percent'] = $row['allocation_percent'] === null
            ? null
            : bcadd($this->normalizeDecimal($row['allocation_percent']), '0', 4);
        $row['by_product_credit'] = '0.00';
        $row['allocated_total_cost'] = '0.00';
        $row['allocated_unit_cost'] = '0.000000';

        return $row;
    }

    private function normalizeDecimal(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '0';
        }

        if (preg_match('/^[+-]?\d+(?:\.\d+)?$/', $value) === 1) {
            return $value;
        }

        return is_numeric($value) ? sprintf('%.8F', (float) $value) : '0';
    }
}

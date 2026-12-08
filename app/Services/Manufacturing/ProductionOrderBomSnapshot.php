<?php

namespace App\Services\Manufacturing;

use App\Models\BomVersion;

/**
 * Snapshot kebutuhan material perintah produksi dari ledakan BOM (T4B-PR3a, #1084).
 *
 * Memakai {@see BomExploderService} (BCMath, waste ikut dihitung) lalu meratakan hasilnya menjadi baris
 * `production_order_items`: `quantity_planned` = kebutuhan agregat (sudah termasuk waste) dan
 * `waste_percentage` = waste efektif BOM yang tersimpan sebagai snapshot. Bila satu bahan muncul di beberapa
 * baris dengan waste berbeda, waste efektif = (total kebutuhan / total kebutuhan tanpa waste - 1) x 100.
 */
class ProductionOrderBomSnapshot
{
    private const SCALE = 8;

    public function __construct(private readonly BomExploderService $exploder) {}

    /**
     * @return list<array{product_id: int, unit_id: int|null, quantity_planned: string, waste_percentage: string, warehouse_id: int|null}>
     */
    public function itemsFor(BomVersion $version, string $quantity, ?int $warehouseId, ?int $scopedBranchId = null): array
    {
        $version->loadMissing('header');

        $result = $this->exploder->explode($version->header, $quantity, $version, $warehouseId, $scopedBranchId, $version->header->company_id !== null ? (int) $version->header->company_id : null);
        $wasteByProduct = $this->wasteByProduct($result['tree']);

        $items = [];

        foreach ($result['raw_materials'] as $material) {
            $productId = (int) $material['product_id'];

            $items[] = [
                'product_id' => $productId,
                'unit_id' => $material['unit_id'] !== null ? (int) $material['unit_id'] : null,
                'quantity_planned' => (string) $material['required_quantity'],
                'waste_percentage' => $this->effectiveWaste($wasteByProduct[$productId] ?? []),
                'warehouse_id' => $warehouseId,
            ];
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<int, list<array{required: string, waste: string}>>  $carry
     * @return array<int, list<array{required: string, waste: string}>>
     */
    private function wasteByProduct(array $nodes, array $carry = []): array
    {
        foreach ($nodes as $node) {
            if ($node['is_sub_assembly']) {
                $carry = $this->wasteByProduct($node['children'], $carry);

                continue;
            }

            $carry[(int) $node['product_id']][] = [
                'required' => (string) $node['required_quantity'],
                'waste' => (string) $node['waste_percentage'],
            ];
        }

        return $carry;
    }

    /**
     * @param  list<array{required: string, waste: string}>  $occurrences
     */
    private function effectiveWaste(array $occurrences): string
    {
        if ($occurrences === []) {
            return '0.00';
        }

        $distinct = array_unique(array_column($occurrences, 'waste'));

        if (count($distinct) === 1) {
            return bcadd($occurrences[0]['waste'], '0', 2);
        }

        $required = '0';
        $base = '0';

        foreach ($occurrences as $occurrence) {
            $factor = bcadd('1', bcdiv($occurrence['waste'], '100', self::SCALE), self::SCALE);
            $required = bcadd($required, $occurrence['required'], self::SCALE);
            $base = bcadd($base, bcdiv($occurrence['required'], $factor, self::SCALE), self::SCALE);
        }

        if (bccomp($base, '0', self::SCALE) <= 0) {
            return '0.00';
        }

        $percentage = bcmul(bcsub(bcdiv($required, $base, self::SCALE), '1', self::SCALE), '100', self::SCALE);

        return bcadd($percentage, '0.005', 2);
    }
}

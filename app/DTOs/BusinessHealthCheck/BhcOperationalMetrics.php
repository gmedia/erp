<?php

declare(strict_types=1);

namespace App\DTOs\BusinessHealthCheck;

/**
 * Metrik operasional D3 (BHC-PR3, #1211): persediaan, ketepatan pengadaan, dan produksi. Seluruh nilai uang
 * berupa string desimal skala 2 (BCMath, tanpa float) dalam IDR dasar.
 */
final readonly class BhcOperationalMetrics
{
    public function __construct(
        public string $inventoryValue = '0.00',
        public string $openingInventoryValue = '0.00',
        public string $averageInventoryValue = '0.00',
        /** Nilai stok slow-moving (>= 90 hari tanpa pergerakan) + lot kedaluwarsa <= +30 hari, unik per produk-gudang. */
        public string $atRiskInventoryValue = '0.00',
        public string $stocktakeVarianceValue = '0.00',
        public string $stockAdjustmentValue = '0.00',
        public int $stocktakeCount = 0,
        public int $adjustmentCount = 0,
        public int $purchaseOrdersDue = 0,
        public int $purchaseOrdersOnTime = 0,
        public int $productionOrderCount = 0,
        public string $productionCost = '0.00',
        /** Mutasi akun varians produksi 51200 pada periode (debit - kredit). */
        public string $productionVariance = '0.00',
    ) {}
}

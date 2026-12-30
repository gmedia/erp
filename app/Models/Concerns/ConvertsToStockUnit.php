<?php

namespace App\Models\Concerns;

use App\Support\Accounting\BcMath;

/**
 * Baris dokumen yang jumlah dan harganya memakai satuan dokumen (#2246).
 *
 * Nilai rupiah, jurnal, dan pencocokan antardokumen tetap memakai satuan dokumen. Konversi hanya dilakukan saat angka
 * masuk ke stok. Model pemakai wajib mendaftarkan `conversion_factor` di `$fillable`.
 */
trait ConvertsToStockUnit
{
    public function conversionFactor(): string
    {
        $factor = (string) ($this->getAttribute('conversion_factor') ?? '1');

        return bccomp($factor, '0', 4) > 0 ? $factor : '1';
    }

    public function usesStockUnit(): bool
    {
        return bccomp($this->conversionFactor(), '1', 4) === 0;
    }

    /**
     * Jumlah dalam satuan stok (skala 2, sama dengan ledger stok).
     */
    public function toStockQuantity(string $quantity): string
    {
        return $this->usesStockUnit() ? $quantity : BcMath::round(bcmul($quantity, $this->conversionFactor(), 8), 2);
    }

    /**
     * Harga per satuan stok (skala 2, sama dengan `stock_movements.unit_cost`).
     */
    public function toStockUnitCost(string $unitPrice): string
    {
        return $this->usesStockUnit() ? $unitPrice : BcMath::round(bcdiv($unitPrice, $this->conversionFactor(), 8), 2);
    }

    protected function initializeConvertsToStockUnit(): void
    {
        $this->mergeCasts(['conversion_factor' => 'decimal:4']);
    }
}

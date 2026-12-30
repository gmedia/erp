<?php

namespace App\Actions\Products;

use App\Models\Product;

/**
 * Menyelaraskan satuan tambahan produk (#2246). Dokumen yang sudah ada menyimpan faktornya sendiri, jadi tidak berubah.
 */
class SyncProductUnitConversionsAction
{
    /**
     * @param  list<array{unit_id: int|string, factor: int|float|string}>  $conversions
     */
    public function execute(Product $product, array $conversions): void
    {
        $product->unitConversions()
            ->whereNotIn('unit_id', array_map(static fn (array $row): int => (int) $row['unit_id'], $conversions))
            ->delete();

        foreach ($conversions as $row) {
            $product->unitConversions()->updateOrCreate(
                ['unit_id' => (int) $row['unit_id']],
                ['factor' => (string) $row['factor']],
            );
        }
    }
}

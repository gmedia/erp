<?php

namespace App\Actions\PurchaseRfqs;

use App\Models\PurchaseRfq;
use App\Models\PurchaseRfqSupplier;

/**
 * Ganti daftar pemasok yang diundang ke RFQ. Hanya dipanggil saat RFQ masih draft.
 */
class SyncPurchaseRfqSuppliersAction
{
    /**
     * @param  array<int, array<string, mixed>>  $suppliers
     */
    public function execute(PurchaseRfq $purchaseRfq, array $suppliers): void
    {
        $purchaseRfq->suppliers()->delete();

        foreach (array_values($suppliers) as $supplier) {
            $purchaseRfq->suppliers()->create([
                'supplier_id' => (int) $supplier['supplier_id'],
                'status' => PurchaseRfqSupplier::STATUS_INVITED,
                'notes' => $supplier['notes'] ?? null,
            ]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Jobs\SalesOrders\FillSalesBackordersJob;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Meminta pengisian kekurangan pesanan setelah stok atau reservasi suatu produk dan gudang berubah (#2261).
 *
 * Diperiksa setelah commit, karena saldo dan reservasi baru benar saat itu. Tanpa kekurangan terbuka, yang terjadi hanya
 * satu pembacaan ringan dan tidak ada pekerjaan antrean.
 */
class SalesBackorderFillQueue
{
    public function __construct(private readonly SalesOrderShortageReader $shortages) {}

    /**
     * @param  list<array{0: int, 1: int}>  $pairs  [product_id, warehouse_id]
     */
    public function afterCommit(array $pairs): void
    {
        if ($pairs === []) {
            return;
        }

        DB::afterCommit(function () use ($pairs): void {
            try {
                foreach ($this->shortages->waitingTargets($pairs) as $target) {
                    FillSalesBackordersJob::dispatch(
                        $target['product_id'],
                        $target['warehouse_id'],
                        $target['company_id'],
                    );
                }
            } catch (Throwable $exception) {
                // Dokumen stoknya sudah tersimpan, jadi antrean yang mati tidak boleh membuatnya tampak gagal.
                // `sales-backorders:fill` mengisi yang terlewat.
                report($exception);
            }
        });
    }
}

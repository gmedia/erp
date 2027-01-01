<?php

declare(strict_types=1);

namespace App\Jobs\SalesOrders;

use App\Actions\SalesOrders\FillSalesBackordersAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Mengisi kekurangan pesanan untuk satu produk dan gudang (#2261). Aman diulang: jumlahnya dihitung ulang setelah kunci.
 *
 * Unik hanya sampai mulai diproses. Stok yang masuk saat pekerjaan ini berjalan harus tetap bisa mengantre lagi.
 */
class FillSalesBackordersJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    public int $uniqueFor = 600;

    public function __construct(
        public readonly int $productId,
        public readonly int $warehouseId,
        public readonly ?int $companyId = null,
    ) {}

    public function uniqueId(): string
    {
        return $this->productId . ':' . $this->warehouseId;
    }

    public function handle(FillSalesBackordersAction $action): void
    {
        $action->execute($this->productId, $this->warehouseId, $this->companyId);
    }
}

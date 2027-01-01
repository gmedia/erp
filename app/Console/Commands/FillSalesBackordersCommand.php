<?php

namespace App\Console\Commands;

use App\Actions\SalesOrders\FillSalesBackordersAction;
use App\Services\Inventory\SalesOrderShortageReader;
use Illuminate\Console\Command;
use Throwable;

/**
 * Jaring pengaman pengisian kekurangan pesanan (#2261): antrean yang gagal, dan reservasi yang lewat batas waktunya.
 */
class FillSalesBackordersCommand extends Command
{
    protected $signature = 'sales-backorders:fill';

    protected $description = 'Isi kekurangan pesanan penjualan dari stok yang tersedia';

    public function handle(SalesOrderShortageReader $shortages, FillSalesBackordersAction $action): int
    {
        $filled = 0;
        $failed = 0;

        foreach ($shortages->waitingTargets() as $target) {
            try {
                $filled += bccomp($action->execute($target['product_id'], $target['warehouse_id'], $target['company_id']), '0', 2) > 0 ? 1 : 0;
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        $this->info(sprintf('Kekurangan pesanan: %d produk per gudang terisi, %d gagal.', $filled, $failed));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

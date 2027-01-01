<?php

declare(strict_types=1);

namespace App\Actions\SalesOrders;

use App\Services\Inventory\SalesOrderShortageReader;
use App\Services\StockReservationService;

/**
 * Membagikan stok yang tersedia ke pesanan yang masih kurang, dari yang paling lama dikonfirmasi (#2261).
 *
 * Satu transaksi per pesanan, jadi kunci tidak pernah menahan banyak pesanan sekaligus.
 */
class FillSalesBackordersAction
{
    public function __construct(
        private readonly SalesOrderShortageReader $shortages,
        private readonly StockReservationService $reservations,
    ) {}

    /**
     * @return string jumlah yang baru dipesankan, dalam satuan stok
     */
    public function execute(int $productId, int $warehouseId, ?int $companyId = null): string
    {
        $filled = '0.00';

        foreach ($this->shortages->openLines([[$productId, $warehouseId]], $companyId)->pluck('sales_order_id')->unique() as $orderId) {
            if (bccomp($this->reservations->availableToPromise($productId, $warehouseId), '0', 2) <= 0) {
                break;
            }

            $filled = bcadd($filled, $this->reservations->fillShortage($orderId, $productId, $warehouseId), 2);
        }

        return $filled;
    }
}

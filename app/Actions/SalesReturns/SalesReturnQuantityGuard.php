<?php

namespace App\Actions\SalesReturns;

use App\Exceptions\ApiErrorException;
use App\Models\DeliveryOrderItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;

/**
 * Anti over-return (T1B-PR8): qty retur per baris DO tidak boleh melebihi
 *
 *   qty terkirim (DO) - qty retur `confirmed` lain yang merujuk baris DO yang sama.
 *
 * Retur `draft` dan `cancelled` tidak mengurangi batas. Dipanggil di bawah kunci baris DO
 * (lockForUpdate) oleh pemanggil transaksi, sehingga dua retur bersamaan tidak lolos bersama.
 */
class SalesReturnQuantityGuard
{
    public function assertWithinReturnable(DeliveryOrderItem $doItem, string $quantity, ?int $excludeReturnId = null): void
    {
        if (bccomp($quantity, '0', 2) <= 0) {
            throw ApiErrorException::translated(422, 'sales_return.quantity_invalid', 'sales_returns.quantity_invalid');
        }

        $alreadyReturned = $this->confirmedReturnedQuantity($doItem->id, $excludeReturnId);
        $returnable = bcsub((string) $doItem->quantity_delivered, $alreadyReturned, 2);

        if (bccomp($quantity, $returnable, 2) > 0) {
            throw ApiErrorException::translated(422, 'sales_return.over_return', 'sales_returns.over_return');
        }
    }

    /**
     * Jumlah qty retur `confirmed` untuk satu baris DO, tidak termasuk retur $excludeReturnId.
     */
    private function confirmedReturnedQuantity(int $deliveryOrderItemId, ?int $excludeReturnId): string
    {
        $query = SalesReturnItem::query()
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->where('sales_return_items.delivery_order_item_id', $deliveryOrderItemId)
            ->where('sales_returns.status', SalesReturn::STATUS_CONFIRMED);

        if ($excludeReturnId !== null) {
            $query->where('sales_returns.id', '!=', $excludeReturnId);
        }

        $total = $query->sum('sales_return_items.quantity');

        return number_format((float) $total, 2, '.', '');
    }
}

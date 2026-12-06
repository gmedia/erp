<?php

namespace App\Actions\SalesReturns;

use App\Exceptions\ApiErrorException;
use App\Models\DeliveryOrderItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;

/**
 * Anti over-return (T1B-PR8). Kebijakan TUNGGAL (dipakai juga oleh deliveryOrderItemOptions):
 *
 *   qty terkirim (DO) - qty retur `draft` + `confirmed` lain yang merujuk baris DO yang sama.
 *
 * Retur itu sendiri (excludeReturnId) dikecualikan agar retur yang sedang diedit tidak menghitung
 * dirinya. Retur `cancelled` tidak mengurangi batas. Dipanggil di bawah kunci baris DO
 * (lockForUpdate) oleh pemanggil transaksi, sehingga dua retur bersamaan tidak lolos bersama.
 */
class SalesReturnQuantityGuard
{
    /** Status retur yang masih "memakan" sisa surat jalan (draft menahan kuota sampai dibatalkan/dihapus). */
    public const CONSUMING_STATUSES = [SalesReturn::STATUS_DRAFT, SalesReturn::STATUS_CONFIRMED];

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
     * Jumlah qty retur `draft`/`confirmed` untuk satu baris DO, tidak termasuk retur $excludeReturnId.
     */
    private function confirmedReturnedQuantity(int $deliveryOrderItemId, ?int $excludeReturnId): string
    {
        $query = SalesReturnItem::query()
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->where('sales_return_items.delivery_order_item_id', $deliveryOrderItemId)
            ->whereIn('sales_returns.status', self::CONSUMING_STATUSES);

        if ($excludeReturnId !== null) {
            $query->where('sales_returns.id', '!=', $excludeReturnId);
        }

        $total = $query->sum('sales_return_items.quantity');

        return number_format((float) $total, 2, '.', '');
    }
}

<?php

namespace App\Actions\SalesOrders;

use App\Actions\SalesOrders\Concerns\ResolvesSalesOrderBilledStatus;
use App\Models\SalesOrder;
use App\Support\Database\TransactionRetrier;
use Closure;

/**
 * Menjalankan perubahan retur atau nota kreditnya, lalu menghitung ulang status tagih SO asalnya (#2058).
 *
 * Batas tagih SO bergeser saat retur dikonfirmasi atau dibatalkan, dan saat nota kreditnya diterapkan atau dibatalkan.
 * Tanpa hitung ulang, pesanan bisa tertahan di `partially_billed` tanpa sisa, atau `completed` padahal masih ada sisa.
 *
 * SO dikunci sebelum perubahan, sama dengan urutan kunci penagihan, supaya batasnya tidak bergeser di tengah penagihan.
 */
class RefreshSalesOrderBilledStatusAction
{
    use ResolvesSalesOrderBilledStatus;

    /** @var list<string> Status yang ditentukan penagihan; status lain mengikuti pengiriman. */
    private const BILLED_STATUSES = [
        SalesOrder::STATUS_PARTIALLY_BILLED,
        SalesOrder::STATUS_COMPLETED,
    ];

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $change  Dijalankan di dalam transaksi setelah SO terkunci
     * @return TReturn
     */
    public function execute(?int $salesOrderId, Closure $change): mixed
    {
        return TransactionRetrier::run(function () use ($salesOrderId, $change): mixed {
            $order = $salesOrderId === null
                ? null
                : SalesOrder::query()->whereKey($salesOrderId)->lockForUpdate()->first();

            $result = $change();

            if ($order !== null) {
                $this->refresh($order);
            }

            return $result;
        }, 'concurrency.conflict');
    }

    private function refresh(SalesOrder $order): void
    {
        if ($order->billing_mode !== SalesOrder::BILLING_MODE_STANDARD
            || ! in_array($order->status, self::BILLED_STATUSES, true)) {
            return;
        }

        $order->forceFill(['status' => $this->nextBilledStatus($order, (string) $order->billed_amount)])->save();
    }
}

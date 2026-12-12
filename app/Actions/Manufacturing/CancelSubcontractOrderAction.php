<?php

namespace App\Actions\Manufacturing;

use App\Models\SubcontractOrder;
use App\Support\Database\TransactionRetrier;

/**
 * Batalkan pesanan subkontrak (T6B-PR5, #1343): hanya draft/issued -> cancelled.
 *
 * Order `in_progress` yang sudah mengeluarkan stok tidak boleh dibatalkan di sini (stok harus
 * dikembalikan lewat alur retur pada PR berikutnya).
 */
class CancelSubcontractOrderAction
{
    public function __construct(private readonly SubcontractOrderGuard $guard) {}

    public function execute(SubcontractOrder $order): SubcontractOrder
    {
        return TransactionRetrier::run(function () use ($order): SubcontractOrder {
            /** @var SubcontractOrder $locked */
            $locked = SubcontractOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertCancellable($locked);

            $this->guard->transition($locked, SubcontractOrder::STATUS_CANCELLED);

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}

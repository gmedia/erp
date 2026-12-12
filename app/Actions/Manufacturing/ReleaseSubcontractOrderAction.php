<?php

namespace App\Actions\Manufacturing;

use App\Models\SubcontractOrder;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Terbitkan pesanan subkontrak ke supplier (T6B-PR5, #1343): draft -> issued.
 *
 * Komponen belum dikeluarkan pada langkah ini; pengeluaran stok terjadi lewat
 * {@see IssueSubcontractComponentsAction} setelah order berstatus `issued`.
 */
class ReleaseSubcontractOrderAction
{
    public function __construct(private readonly SubcontractOrderGuard $guard) {}

    public function execute(SubcontractOrder $order): SubcontractOrder
    {
        return TransactionRetrier::run(function () use ($order): SubcontractOrder {
            /** @var SubcontractOrder $locked */
            $locked = SubcontractOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertReleasable($locked);
            $this->guard->assertHasItems($locked);

            $locked->forceFill([
                'status' => SubcontractOrder::STATUS_ISSUED,
                'issued_at' => Carbon::now(),
            ])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}

<?php

namespace App\Actions\Manufacturing;

use App\Actions\Approvals\CancelApprovalRequestsForEntityAction;
use App\Exceptions\ApiErrorException;
use App\Models\ProductionOrder;
use App\Support\Database\TransactionRetrier;

/**
 * Batalkan perintah produksi (T4B-PR3a, #1084): hanya dari `draft` atau `released`. Approval request yang
 * masih berjalan dibatalkan (langkah pending di-skip). Order yang sudah berjalan (konsumsi stok) dibalik di T4B-PR3b.
 */
class CancelProductionOrderAction
{
    public function __construct(private readonly CancelApprovalRequestsForEntityAction $cancelApprovals) {}

    public function execute(ProductionOrder $order): ProductionOrder
    {
        return TransactionRetrier::run(function () use ($order): ProductionOrder {
            /** @var ProductionOrder $locked */
            $locked = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);

            if (! in_array($locked->status, [ProductionOrder::STATUS_DRAFT, ProductionOrder::STATUS_RELEASED], true)) {
                throw ApiErrorException::translated(422, 'manufacturing.production_order_not_cancellable', 'manufacturing.production_order_not_cancellable');
            }

            $this->cancelApprovals->execute($locked->getMorphClass(), (int) $locked->id);

            $locked->update(['status' => ProductionOrder::STATUS_CANCELLED]);

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}

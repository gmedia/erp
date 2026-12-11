<?php

namespace App\Actions\Manufacturing;

use App\Exceptions\ApiErrorException;
use App\Models\SubcontractOrder;

/**
 * Pemeriksaan status bersama aksi pesanan subkontrak (T6B-PR5, #1343).
 */
class SubcontractOrderGuard
{
    public function assertEditable(SubcontractOrder $order): void
    {
        if ($order->status !== SubcontractOrder::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'manufacturing.subcontract_order_not_editable', 'manufacturing.subcontract_order_not_editable');
        }
    }

    public function assertReleasable(SubcontractOrder $order): void
    {
        if ($order->status !== SubcontractOrder::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'manufacturing.subcontract_order_not_releasable', 'manufacturing.subcontract_order_not_releasable');
        }
    }

    public function assertCancellable(SubcontractOrder $order): void
    {
        if (! in_array($order->status, [SubcontractOrder::STATUS_DRAFT, SubcontractOrder::STATUS_ISSUED], true)) {
            throw ApiErrorException::translated(422, 'manufacturing.subcontract_order_not_cancellable', 'manufacturing.subcontract_order_not_cancellable');
        }
    }

    public function assertIssuable(SubcontractOrder $order): void
    {
        if (! in_array($order->status, [SubcontractOrder::STATUS_ISSUED, SubcontractOrder::STATUS_IN_PROGRESS], true)) {
            throw ApiErrorException::translated(422, 'manufacturing.subcontract_order_not_issuable', 'manufacturing.subcontract_order_not_issuable');
        }
    }

    public function assertReceivable(SubcontractOrder $order): void
    {
        if ($order->status !== SubcontractOrder::STATUS_IN_PROGRESS) {
            throw ApiErrorException::translated(422, 'manufacturing.subcontract_order_not_receivable', 'manufacturing.subcontract_order_not_receivable');
        }
    }

    public function assertHasItems(SubcontractOrder $order): void
    {
        if (! $order->items()->exists()) {
            throw ApiErrorException::translated(422, 'manufacturing.subcontract_order_no_items', 'manufacturing.subcontract_order_no_items');
        }
    }

    public function transition(SubcontractOrder $order, string $status): void
    {
        if (! $order->canTransitionTo($status)) {
            throw ApiErrorException::translated(422, 'manufacturing.subcontract_order_invalid_status_transition', 'manufacturing.subcontract_order_invalid_status_transition');
        }

        $order->forceFill(['status' => $status])->save();
    }
}

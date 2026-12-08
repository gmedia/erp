<?php

namespace App\Actions\Manufacturing;

use App\Exceptions\ApiErrorException;
use App\Models\ApprovalRequest;
use App\Models\ProductionOrder;

/**
 * Pemeriksaan status bersama untuk aksi perintah produksi (T4B-PR3a, #1084).
 */
class ProductionOrderGuard
{
    /**
     * Order boleh diubah/dihapus hanya saat `draft` dan belum diajukan.
     */
    public function assertEditable(ProductionOrder $order): void
    {
        $this->assertDraft($order);

        if ($order->submitted_at !== null) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_submitted_locked', 'manufacturing.production_order_submitted_locked');
        }
    }

    public function assertDraft(ProductionOrder $order): void
    {
        if ($order->status !== ProductionOrder::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_not_draft', 'manufacturing.production_order_not_draft');
        }
    }

    public function hasActiveApproval(ProductionOrder $order): bool
    {
        return ApprovalRequest::query()
            ->where('approvable_type', $order->getMorphClass())
            ->where('approvable_id', $order->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->exists();
    }

    public function assertHasItems(ProductionOrder $order): void
    {
        if (! $order->items()->exists()) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_no_items', 'manufacturing.production_order_no_items');
        }
    }
}

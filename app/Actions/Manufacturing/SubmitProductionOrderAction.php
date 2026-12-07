<?php

namespace App\Actions\Manufacturing;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Models\ProductionOrder;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\Auth;

/**
 * Ajukan perintah produksi (T4B-PR3a, #1084): order tetap `draft` namun terkunci (`submitted_at` terisi).
 *
 * Dengan ApprovalFlow aktif untuk `production_order`, approval request dibuat dan rilis terjadi lewat
 * persetujuan akhir. Tanpa alur aktif, order menunggu aksi rilis langsung oleh pengguna lain (SoD tetap berlaku).
 */
class SubmitProductionOrderAction
{
    public function __construct(
        private readonly TriggerApprovalAction $triggerApproval,
        private readonly ProductionOrderGuard $guard,
    ) {}

    public function execute(ProductionOrder $order): ProductionOrder
    {
        return TransactionRetrier::run(function () use ($order): ProductionOrder {
            /** @var ProductionOrder $locked */
            $locked = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertEditable($locked);
            $this->guard->assertHasItems($locked);

            $locked->update([
                'submitted_by' => Auth::id(),
                'submitted_at' => now(),
            ]);

            $this->triggerApproval->execute($locked, []);

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}

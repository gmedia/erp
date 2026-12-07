<?php

namespace App\Actions\Manufacturing;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Exceptions\ApiErrorException;
use App\Models\ProductionOrder;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\Auth;

/**
 * Rilis langsung perintah produksi tanpa ApprovalFlow (T4B-PR3a, #1084): draft -> released.
 *
 * Hanya berlaku bila TIDAK ada alur persetujuan aktif. Bila alur ada (atau approval request masih berjalan),
 * rilis hanya lewat persetujuan akhir. Segregation of duties (EnforcesApprovalSoD) tetap ditegakkan:
 * pengaju dan pembuat order tidak boleh merilisnya.
 */
class ReleaseProductionOrderAction
{
    public function __construct(
        private readonly TriggerApprovalAction $triggerApproval,
        private readonly ProductionOrderGuard $guard,
    ) {}

    public function execute(ProductionOrder $order, int $userId): ProductionOrder
    {
        return TransactionRetrier::run(function () use ($order, $userId): ProductionOrder {
            /** @var ProductionOrder $locked */
            $locked = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertDraft($locked);

            if ($this->guard->hasActiveApproval($locked)) {
                throw ApiErrorException::translated(422, 'manufacturing.production_order_pending_approval', 'manufacturing.production_order_pending_approval');
            }

            if ($this->triggerApproval->hasApplicableFlow($locked)) {
                throw ApiErrorException::translated(422, 'manufacturing.production_order_approval_required', 'manufacturing.production_order_approval_required');
            }

            if (in_array($userId, $locked->forbidsSelfApprovalUserIds(), true)) {
                throw ApiErrorException::translated(403, 'approval.self_approval_forbidden', 'approval.self_approval_forbidden');
            }

            $this->guard->assertHasItems($locked);

            $locked->update([
                'status' => ProductionOrder::STATUS_RELEASED,
                'approved_by' => $userId,
                'approved_at' => now(),
                'released_by' => Auth::id() ?? $userId,
                'released_at' => now(),
            ]);

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}

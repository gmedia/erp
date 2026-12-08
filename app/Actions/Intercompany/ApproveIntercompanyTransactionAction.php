<?php

namespace App\Actions\Intercompany;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Exceptions\ApiErrorException;
use App\Models\ApprovalRequest;
use App\Models\IntercompanyTransaction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Persetujuan langsung (tanpa ApprovalFlow) transaksi antar perusahaan (T4D-PR4, #1093).
 *
 * Hanya untuk dokumen `pending_approval` yang TIDAK sedang berada dalam alur persetujuan aktif;
 * bila ada alur aktif atau alur yang berlaku, selesaikan lewat Kotak Persetujuan. SoD `EnforcesApprovalSoD` ditegakkan:
 * pengaju dan pembuat dokumen ditolak 403.
 */
class ApproveIntercompanyTransactionAction
{
    public function __construct(
        private readonly TriggerApprovalAction $approvals,
    ) {}

    public function execute(IntercompanyTransaction $transaction): IntercompanyTransaction
    {
        return DB::transaction(function () use ($transaction): IntercompanyTransaction {
            /** @var IntercompanyTransaction $locked */
            $locked = IntercompanyTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($locked->status !== IntercompanyTransaction::STATUS_PENDING_APPROVAL) {
                throw ApiErrorException::translated(422, 'intercompany.not_pending_approval', 'intercompany.not_pending_approval');
            }

            $userId = (int) Auth::id();

            if (in_array($userId, $locked->forbidsSelfApprovalUserIds(), true)) {
                throw ApiErrorException::translated(403, 'approval.self_approval_forbidden', 'approval.self_approval_forbidden');
            }

            $flowActive = ApprovalRequest::query()
                ->where('approvable_type', IntercompanyTransaction::class)
                ->where('approvable_id', $locked->id)
                ->whereIn('status', ['pending', 'in_progress'])
                ->exists();

            // Alur yang diaktifkan belakangan (setelah submit) tidak boleh dilewati lewat approve langsung.
            if ($flowActive || $this->approvals->hasApplicableFlow($locked)) {
                throw ApiErrorException::translated(422, 'intercompany.approval_flow_active', 'intercompany.approval_flow_active');
            }

            $locked->update([
                'status' => IntercompanyTransaction::STATUS_APPROVED,
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);

            return $locked->refresh()->load(IntercompanyTransaction::RESOURCE_RELATIONS);
        });
    }
}

<?php

namespace App\Actions\ExpenseClaims;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Exceptions\ApiErrorException;
use App\Models\ExpenseClaim;
use Illuminate\Support\Facades\DB;

/**
 * Ajukan klaim beban ke alur persetujuan (T3B-PR2, #1049): draft|rejected -> pending_approval.
 *
 * Status dikunci dan dicek ulang di dalam transaksi agar pengajuan ganda tidak lolos.
 * Alur dipilih dari ApprovalFlow aktif untuk tipe dokumen (tanpa kode hardcode).
 */
class SubmitExpenseClaimAction
{
    public function __construct(
        private readonly TriggerApprovalAction $triggerApproval,
    ) {}

    public function execute(ExpenseClaim $claim): ExpenseClaim
    {
        return DB::transaction(function () use ($claim): ExpenseClaim {
            /** @var ExpenseClaim $locked */
            $locked = ExpenseClaim::query()->lockForUpdate()->findOrFail($claim->id);

            if (! in_array($locked->status, [ExpenseClaim::STATUS_DRAFT, ExpenseClaim::STATUS_REJECTED], true)) {
                throw ApiErrorException::translated(422, 'treasury.not_draft', 'treasury.not_draft');
            }

            $approval = $this->triggerApproval->execute($locked, []);

            if ($approval === null) {
                throw ApiErrorException::translated(422, 'treasury.approval_flow_missing', 'treasury.approval_flow_missing');
            }

            $locked->update([
                'status' => ExpenseClaim::STATUS_PENDING_APPROVAL,
                'rejection_reason' => null,
            ]);

            return $locked->refresh()->load(ExpenseClaim::RESOURCE_RELATIONS);
        });
    }
}

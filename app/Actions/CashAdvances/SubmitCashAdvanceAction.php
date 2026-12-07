<?php

namespace App\Actions\CashAdvances;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Exceptions\ApiErrorException;
use App\Models\CashAdvance;
use Illuminate\Support\Facades\DB;

/**
 * Ajukan uang muka ke alur persetujuan (T3B-PR2, #1049): draft -> pending_approval.
 *
 * Status dikunci dan dicek ulang di dalam transaksi agar pengajuan ganda tidak lolos.
 * Tanpa alur persetujuan aktif untuk tipe dokumen ini, pengajuan ditolak 422 (treasury.approval_flow_missing):
 * dokumen tidak pernah lolos ke approved tanpa approval request.
 */
class SubmitCashAdvanceAction
{
    public function __construct(
        private readonly TriggerApprovalAction $triggerApproval,
    ) {}

    public function execute(CashAdvance $advance): CashAdvance
    {
        return DB::transaction(function () use ($advance): CashAdvance {
            /** @var CashAdvance $locked */
            $locked = CashAdvance::query()->lockForUpdate()->findOrFail($advance->id);

            if (! in_array($locked->status, [CashAdvance::STATUS_DRAFT], true)) {
                throw ApiErrorException::translated(422, 'treasury.not_draft', 'treasury.not_draft');
            }

            // Alur dipilih dari ApprovalFlow aktif untuk tipe dokumen ini (tanpa kode hardcode).
            $approval = $this->triggerApproval->execute($locked, []);

            if ($approval === null) {
                throw ApiErrorException::translated(
                    422,
                    'treasury.approval_flow_missing',
                    'treasury.approval_flow_missing',
                );
            }

            $locked->update([
                'status' => CashAdvance::STATUS_PENDING_APPROVAL,
                'rejection_reason' => null,
            ]);

            return $locked->refresh()->load(CashAdvance::RESOURCE_RELATIONS);
        });
    }
}

<?php

namespace App\Actions\Hr;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Exceptions\ApiErrorException;
use App\Models\PayrollRun;
use Illuminate\Support\Facades\DB;

/**
 * Mengajukan payroll run ke ApprovalFlow (T3A-PR5a, #1055).
 *
 * Hanya dari `calculated` dengan minimal satu item. ApprovalFlow aktif bersifat wajib: tanpa flow,
 * pengajuan ditolak (422) dan status tidak berubah, sehingga gaji tidak pernah disetujui tanpa kontrol.
 */
class SubmitPayrollRunAction
{
    public function __construct(
        private readonly TriggerApprovalAction $triggerApproval,
    ) {}

    public function execute(PayrollRun $run, int $submitterId): PayrollRun
    {
        return DB::transaction(function () use ($run, $submitterId): PayrollRun {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->getKey());

            if ($locked->status !== PayrollRun::STATUS_CALCULATED || ! $locked->items()->exists()) {
                throw ApiErrorException::translated(422, 'hr.payroll_run_invalid_status', 'hr.payroll_run_invalid_status');
            }

            $locked->update([
                'status' => PayrollRun::STATUS_PENDING_APPROVAL,
                'submitted_by' => $submitterId,
            ]);

            if ($this->triggerApproval->execute($locked, []) === null) {
                throw ApiErrorException::translated(422, 'hr.payroll_run_no_approval_flow', 'hr.payroll_run_no_approval_flow');
            }

            return $locked->refresh();
        });
    }
}

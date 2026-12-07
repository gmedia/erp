<?php

namespace App\Actions\Hr;

use App\Models\PayrollRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Menandai payroll run `approved` setelah langkah final ApprovalFlow (T3A-PR5a, #1055).
 * Dipanggil oleh listener MirrorPayrollRunApprovalStatus. Run yang tidak lagi `pending_approval`
 * (mis. `cancelled`) tidak pernah dibangkitkan kembali.
 */
class ApprovePayrollRunAction
{
    public function execute(int $runId, int $approverId, ?Carbon $approvedAt = null): void
    {
        DB::transaction(function () use ($runId, $approverId, $approvedAt): void {
            $run = PayrollRun::query()->lockForUpdate()->find($runId);

            if ($run === null || $run->status !== PayrollRun::STATUS_PENDING_APPROVAL) {
                return;
            }

            $run->update([
                'status' => PayrollRun::STATUS_APPROVED,
                'approved_by' => $approverId,
                'approved_at' => $approvedAt ?? now(),
            ]);
        });
    }
}

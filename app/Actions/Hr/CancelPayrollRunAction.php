<?php

namespace App\Actions\Hr;

use App\Exceptions\ApiErrorException;
use App\Models\PayrollRun;
use Illuminate\Support\Facades\DB;

/**
 * Membatalkan payroll run (T3A-PR5a, #1055): membuka kunci absensi dan lembur terkait serta
 * membatalkan ApprovalRequest aktif agar listener tidak membangkitkan run yang sudah batal.
 */
class CancelPayrollRunAction
{
    public function __construct(
        private readonly PayrollRunSourceLocks $locks,
        private readonly CancelActiveApprovalRequestsAction $cancelActiveApprovals,
    ) {}

    public function execute(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run): PayrollRun {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->getKey());

            if (! in_array($locked->status, PayrollRun::CANCELLABLE_STATUSES, true)) {
                throw ApiErrorException::translated(422, 'hr.payroll_run_invalid_status', 'hr.payroll_run_invalid_status');
            }

            $this->cancelActiveApprovals->execute($locked);

            $this->locks->unlock($locked);
            $locked->update(['status' => PayrollRun::STATUS_CANCELLED]);

            return $locked->refresh();
        });
    }
}

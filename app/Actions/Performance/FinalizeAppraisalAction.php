<?php

namespace App\Actions\Performance;

use App\Exceptions\ApiErrorException;
use App\Models\AppraisalCycle;
use App\Models\EmployeeAppraisal;
use Illuminate\Support\Facades\DB;

/**
 * Finalisasi penilaian (T6D-PR3, #1393). Hanya dari `calibrated`, dan siklus wajib `active`.
 * Terminal: penilaian yang sudah difinalisasi tidak dapat diubah lagi.
 */
class FinalizeAppraisalAction
{
    public function __construct(private readonly AppraisalStateMachine $machine) {}

    public function handle(EmployeeAppraisal $appraisal): EmployeeAppraisal
    {
        return DB::transaction(function () use ($appraisal): EmployeeAppraisal {
            /** @var EmployeeAppraisal $locked */
            $locked = EmployeeAppraisal::query()->whereKey($appraisal->id)->lockForUpdate()->firstOrFail();
            $cycle = AppraisalCycle::query()->whereKey($locked->appraisal_cycle_id)->lockForUpdate()->firstOrFail();

            $this->machine->assertMutable($locked, $cycle);
            $this->machine->assertTransition($locked, EmployeeAppraisal::STATUS_FINALIZED);

            if ($cycle->status !== AppraisalCycle::STATUS_ACTIVE) {
                throw ApiErrorException::translated(422, 'performance.cycle_not_active', 'performance.cycle_not_active');
            }

            $locked->update([
                'status' => EmployeeAppraisal::STATUS_FINALIZED,
                'finalized_at' => now(),
            ]);

            return $locked->refresh();
        });
    }
}

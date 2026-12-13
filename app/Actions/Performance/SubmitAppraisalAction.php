<?php

namespace App\Actions\Performance;

use App\Models\AppraisalCycle;
use App\Models\AppraisalScore;
use App\Models\EmployeeAppraisal;
use Illuminate\Support\Facades\DB;

/**
 * Submit penilaian `draft -> submitted` (T6D-PR3, #1393). Total skor dihitung ulang dari nilai
 * tersimpan memakai {@see ComputeAppraisalScoreAction} agar total selalu konsisten dengan bobot.
 */
class SubmitAppraisalAction
{
    public function __construct(
        private readonly AppraisalStateMachine $machine,
        private readonly ComputeAppraisalScoreAction $compute,
    ) {}

    public function handle(EmployeeAppraisal $appraisal): EmployeeAppraisal
    {
        return DB::transaction(function () use ($appraisal): EmployeeAppraisal {
            /** @var EmployeeAppraisal $locked */
            $locked = EmployeeAppraisal::query()->whereKey($appraisal->id)->lockForUpdate()->firstOrFail();
            $cycle = AppraisalCycle::query()->whereKey($locked->appraisal_cycle_id)->lockForUpdate()->firstOrFail();

            $this->machine->assertMutable($locked, $cycle);
            $this->machine->assertTransition($locked, EmployeeAppraisal::STATUS_SUBMITTED);

            $scores = AppraisalScore::query()
                ->with('indicator')
                ->where('employee_appraisal_id', $locked->id)
                ->get();

            $result = $this->compute->handle($scores->map(function (AppraisalScore $score): array {
                $indicator = $score->indicator;

                return [
                    'score' => (string) $score->score,
                    'max_score' => (string) $indicator->max_score,
                    'weight' => (string) $indicator->weight,
                ];
            })->all());

            // Simpan weighted_score per baris agar tampilan & total konsisten.
            foreach ($scores->values() as $index => $score) {
                $score->update(['weighted_score' => $result['weighted'][$index]]);
            }

            $locked->update([
                'status' => EmployeeAppraisal::STATUS_SUBMITTED,
                'total_score' => $result['total'],
                'submitted_at' => now(),
            ]);

            return $locked->refresh();
        });
    }
}

<?php

namespace App\Actions\Recruitment;

use App\Exceptions\ApiErrorException;
use App\Models\JobApplicant;
use Illuminate\Support\Facades\DB;

/**
 * Memindahkan tahap pelamar mengikuti matriks transisi (T6D-PR1, #1391).
 *
 * Tahap terminal (`hired|rejected|withdrawn`) tidak pernah berubah lagi. Transisi di luar matriks
 * ditolak 422 terlokalisasi. Baris dikunci agar dua transisi bersamaan tidak saling menimpa.
 */
class TransitionJobApplicantStageAction
{
    public function execute(JobApplicant $applicant, string $targetStage): JobApplicant
    {
        return DB::transaction(function () use ($applicant, $targetStage): JobApplicant {
            /** @var JobApplicant $locked */
            $locked = JobApplicant::query()->whereKey($applicant->id)->lockForUpdate()->firstOrFail();

            if ($locked->isTerminal()) {
                throw ApiErrorException::translated(
                    422,
                    'recruitment.applicant_stage_terminal',
                    'recruitment.applicant_stage_terminal',
                );
            }

            if (! $locked->canTransitionTo($targetStage)) {
                throw ApiErrorException::translated(
                    422,
                    'recruitment.applicant_stage_invalid',
                    'recruitment.applicant_stage_invalid',
                    ['from' => $locked->stage, 'to' => $targetStage],
                );
            }

            // `hired` hanya lewat ConvertApplicantToEmployeeAction agar karyawan dan tahap konsisten.
            if ($targetStage === JobApplicant::STAGE_HIRED) {
                throw ApiErrorException::translated(
                    422,
                    'recruitment.applicant_stage_invalid',
                    'recruitment.applicant_stage_invalid',
                    ['from' => $locked->stage, 'to' => $targetStage],
                );
            }

            $locked->forceFill(['stage' => $targetStage])->save();

            return $locked->refresh();
        });
    }
}

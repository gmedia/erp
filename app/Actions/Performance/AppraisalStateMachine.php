<?php

namespace App\Actions\Performance;

use App\Exceptions\ApiErrorException;
use App\Models\AppraisalCycle;
use App\Models\EmployeeAppraisal;

/**
 * Matriks transisi penilaian kinerja (T6D-PR3, #1393). Satu sumber kebenaran untuk aksi submit,
 * calibrate, dan finalize.
 *
 *   draft -> submitted -> calibrated -> finalized (terminal)
 *
 * Siklus `closed` bersifat tetap: tidak boleh ada perubahan apa pun pada penilaian di dalamnya.
 */
class AppraisalStateMachine
{
    /**
     * @var array<string, string>
     */
    private const NEXT = [
        EmployeeAppraisal::STATUS_DRAFT => EmployeeAppraisal::STATUS_SUBMITTED,
        EmployeeAppraisal::STATUS_SUBMITTED => EmployeeAppraisal::STATUS_CALIBRATED,
        EmployeeAppraisal::STATUS_CALIBRATED => EmployeeAppraisal::STATUS_FINALIZED,
    ];

    /**
     * Pastikan penilaian boleh diubah (siklus tidak closed; penilaian tidak finalized).
     */
    public function assertMutable(EmployeeAppraisal $appraisal, AppraisalCycle $cycle): void
    {
        if ($cycle->isClosed()) {
            throw ApiErrorException::translated(422, 'performance.cycle_closed', 'performance.cycle_closed');
        }

        if ($appraisal->status === EmployeeAppraisal::STATUS_FINALIZED) {
            throw ApiErrorException::translated(422, 'performance.appraisal_finalized', 'performance.appraisal_finalized');
        }
    }

    /**
     * Pastikan transisi $from -> $to diizinkan; selain itu 422 `performance.invalid_transition`.
     */
    public function assertTransition(EmployeeAppraisal $appraisal, string $to): void
    {
        if ((self::NEXT[$appraisal->status] ?? null) === $to) {
            return;
        }

        throw ApiErrorException::translated(422, 'performance.invalid_transition', 'performance.invalid_transition');
    }
}

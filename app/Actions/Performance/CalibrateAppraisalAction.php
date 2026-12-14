<?php

namespace App\Actions\Performance;

use App\Exceptions\ApiErrorException;
use App\Models\AppraisalCycle;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use Illuminate\Support\Facades\DB;

/**
 * Kalibrasi penilaian oleh atasan/reviewer (T6D-PR3, #1393).
 *
 * SoD: karyawan yang dinilai TIDAK boleh mengkalibrasi penilaiannya sendiri (403). Hanya user
 * yang ditetapkan sebagai reviewer, atau pemegang izin HR (`performance.appraisal.edit`), yang lolos
 * (dicek di controller). Status harus `submitted`.
 */
class CalibrateAppraisalAction
{
    public function __construct(private readonly AppraisalStateMachine $machine) {}

    public function handle(EmployeeAppraisal $appraisal, int $actorUserId, bool $isHrActor): EmployeeAppraisal
    {
        return DB::transaction(function () use ($appraisal, $actorUserId, $isHrActor): EmployeeAppraisal {
            /** @var EmployeeAppraisal $locked */
            $locked = EmployeeAppraisal::query()->whereKey($appraisal->id)->lockForUpdate()->firstOrFail();
            $cycle = AppraisalCycle::query()->whereKey($locked->appraisal_cycle_id)->lockForUpdate()->firstOrFail();

            $this->machine->assertMutable($locked, $cycle);
            $this->machine->assertTransition($locked, EmployeeAppraisal::STATUS_CALIBRATED);

            // SoD: penilai tidak boleh sama dengan karyawan yang dinilai.
            $this->assertNotSelfAppraisal($locked, $actorUserId);

            // Hanya reviewer yang ditetapkan atau HR ber-izin yang boleh mengkalibrasi.
            if (! $isHrActor && (int) $locked->reviewer_user_id !== $actorUserId) {
                throw ApiErrorException::translated(403, 'performance.calibration_forbidden', 'performance.calibration_forbidden');
            }

            $locked->update([
                'status' => EmployeeAppraisal::STATUS_CALIBRATED,
                'calibrated_at' => now(),
            ]);

            return $locked->refresh();
        });
    }

    private function assertNotSelfAppraisal(EmployeeAppraisal $appraisal, int $actorUserId): void
    {
        $employeeUserId = Employee::query()->whereKey($appraisal->employee_id)->value('user_id');

        if ($employeeUserId !== null && (int) $employeeUserId === $actorUserId) {
            throw ApiErrorException::translated(403, 'performance.self_calibration_forbidden', 'performance.self_calibration_forbidden');
        }
    }
}

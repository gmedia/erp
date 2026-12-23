<?php

namespace App\Actions\Hr;

use App\Models\OvertimeRequest;
use App\Services\Hr\OvertimeMultiplierCalculator;
use App\Support\Database\TransactionRetrier;
use Carbon\CarbonImmutable;

/**
 * Pembuatan pengajuan lembur draft (T3A-PR3b, #1044) bersama untuk jalur admin dan ESS.
 *
 * Durasi, pengali, dan divisor dihitung di server; company_id ikut disimpan agar penomoran
 * dan FK konsisten (tanpa default diam-diam).
 */
class CreateOvertimeRequestAction
{
    public function __construct(
        private readonly OvertimeMultiplierCalculator $calculator,
        private readonly GenerateOvertimeRequestNumberAction $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $validated  Payload tervalidasi
     *                                           (overtime_date, start_time, end_time, is_overnight, day_type, reason)
     */
    public function execute(
        int $employeeId,
        int $branchId,
        ?int $companyId,
        array $validated,
        ?int $createdBy,
    ): OvertimeRequest {
        $overtimeDate = CarbonImmutable::parse((string) $validated['overtime_date']);
        $isOvernight = (bool) ($validated['is_overnight'] ?? false);

        $calc = $this->calculator->calculate(
            $overtimeDate,
            (string) $validated['start_time'],
            (string) $validated['end_time'],
            $isOvernight,
            (string) $validated['day_type'],
        );

        // Nomor dan pengajuan satu transaksi: kunci counter bertahan, dan nomor yang didahului perusahaan lain diulang.
        return TransactionRetrier::run(fn (): OvertimeRequest => OvertimeRequest::query()->create([
            'request_number' => $this->numbers->execute($branchId, $overtimeDate, $companyId),
            'employee_id' => $employeeId,
            'branch_id' => $branchId,
            'company_id' => $companyId,
            'overtime_date' => $overtimeDate->toDateString(),
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'is_overnight' => $isOvernight,
            'day_type' => $validated['day_type'],
            'duration_minutes' => $calc['duration_minutes'],
            'multiplier_hours' => $calc['multiplier_hours'],
            'hourly_divisor_snapshot' => $calc['hourly_divisor'],
            'reason' => $validated['reason'],
            'status' => OvertimeRequest::STATUS_DRAFT,
            'created_by' => $createdBy,
        ]), 'concurrency.conflict');
    }
}

<?php

namespace App\Actions\ShiftScheduling;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Employee;
use App\Models\ShiftPattern;
use App\Models\ShiftRotation;
use App\Models\WorkShift;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Menugaskan pola rotasi ke karyawan (T6D-PR5, #1395).
 *
 * Idempoten: input sama (pola, karyawan, tanggal mulai) tidak membuat baris ganda; karena unik di DB,
 * penugasan kedua dilewati. Semua karyawan dan shift harus berada di perusahaan pola (anti-IDOR).
 */
class GenerateShiftRotationsAction
{
    /**
     * @param  list<int>  $employeeIds  id numerik karyawan (sudah divalidasi perusahaan oleh caller)
     * @return array{created: int, skipped: int, rotations: list<ShiftRotation>}
     */
    public function execute(ShiftPattern $pattern, array $employeeIds, Carbon $startDate, ?Carbon $endDate = null): array
    {
        $this->assertPatternShiftsInScope($pattern);

        // Pola legacy tanpa company_id memakai perusahaan default agar penugasan tidak menulis NULL.
        $companyId = (int) ($pattern->company_id ?? app(CompanyScopeResolver::class)->defaultCompanyId());

        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));

        return DB::transaction(function () use ($pattern, $employeeIds, $startDate, $endDate, $companyId): array {
            $created = 0;
            $skipped = 0;
            $rotations = [];

            foreach ($employeeIds as $employeeId) {
                $this->assertEmployeeInCompany($employeeId, $companyId);

                $existing = ShiftRotation::query()
                    ->where('shift_pattern_id', $pattern->id)
                    ->where('employee_id', $employeeId)
                    ->whereDate('start_date', $startDate->toDateString())
                    ->first();

                if ($existing !== null) {
                    $skipped++;
                    $rotations[] = $existing;

                    continue;
                }

                $rotations[] = ShiftRotation::query()->create([
                    'company_id' => $companyId,
                    'shift_pattern_id' => $pattern->id,
                    'employee_id' => $employeeId,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate?->toDateString(),
                    'status' => ShiftRotation::STATUS_ACTIVE,
                ]);
                $created++;
            }

            return ['created' => $created, 'skipped' => $skipped, 'rotations' => $rotations];
        });
    }

    /**
     * Setiap hari kerja pola harus merujuk shift aktif di perusahaan yang sama (bukan shift asing).
     */
    private function assertPatternShiftsInScope(ShiftPattern $pattern): void
    {
        $shiftIds = collect($pattern->pattern)
            ->pluck('work_shift_id')
            ->filter(fn ($id) => $id !== null)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($shiftIds->isEmpty()) {
            return;
        }

        $valid = WorkShift::query()
            ->whereIn('id', $shiftIds)
            ->where('is_active', true)
            ->count();

        if ($valid !== $shiftIds->count()) {
            throw ApiErrorException::translated(
                422,
                'shift_scheduling.pattern_shift_invalid',
                'shift_scheduling.pattern_shift_invalid',
            );
        }
    }

    /**
     * Karyawan wajib punya penempatan aktif di perusahaan pola; selain itu 422 seragam (tanpa membocorkan
     * keberadaan karyawan perusahaan lain).
     */
    private function assertEmployeeInCompany(int $employeeId, int $companyId): void
    {
        $employee = Employee::query()->whereKey($employeeId)->first();

        if ($employee === null || ! $this->employeeBelongsToCompany($employee, $companyId)) {
            throw ApiErrorException::translated(
                422,
                'shift_scheduling.employee_out_of_scope',
                'shift_scheduling.employee_out_of_scope',
            );
        }
    }

    private function employeeBelongsToCompany(Employee $employee, int $companyId): bool
    {
        $employment = $employee->currentEmployment()->first();

        if ($employment === null) {
            return false;
        }

        return (int) $employment->company_id === $companyId;
    }
}

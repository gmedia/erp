<?php

namespace App\Actions\Hr;

use App\Exceptions\ApiErrorException;
use App\Models\PayrollRun;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Membuat payroll run draft (T3A-PR5a, #1055). Kunci alami: cabang + periode + jenis run, hanya untuk run aktif
 * (run `cancelled`/`reversed` melepas slot; unique index `active_slot_key` menjaga race).
 */
class CreatePayrollRunAction
{
    public function __construct(
        private readonly GeneratePayrollRunNumberAction $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(array $validated): PayrollRun
    {
        $branchId = (int) $validated['branch_id'];
        $companyId = isset($validated['company_id']) ? (int) $validated['company_id'] : null;

        try {
            return DB::transaction(function () use ($validated, $branchId, $companyId): PayrollRun {
                $exists = PayrollRun::query()
                    ->where('branch_id', $branchId)
                    ->where('period_year', (int) $validated['period_year'])
                    ->where('period_month', (int) $validated['period_month'])
                    ->where('run_type', (string) $validated['run_type'])
                    ->whereNotIn('status', PayrollRun::SLOT_RELEASING_STATUSES)
                    ->lockForUpdate()
                    ->exists();

                if ($exists) {
                    throw $this->duplicate();
                }

                return PayrollRun::query()->create([
                    'document_number' => $this->numbers->execute($branchId, $companyId),
                    'branch_id' => $branchId,
                    'company_id' => $companyId,
                    'period_year' => (int) $validated['period_year'],
                    'period_month' => (int) $validated['period_month'],
                    'run_type' => (string) $validated['run_type'],
                    'holiday_date' => $validated['holiday_date'] ?? null,
                    'status' => PayrollRun::STATUS_DRAFT,
                    'notes' => $validated['notes'] ?? null,
                ])->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate();
        }
    }

    private function duplicate(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'hr.payroll_run_duplicate', 'hr.payroll_run_duplicate');
    }
}

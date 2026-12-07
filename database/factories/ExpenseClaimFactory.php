<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Employment;
use App\Models\ExpenseClaim;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ExpenseClaim>
 */
class ExpenseClaimFactory extends Factory
{
    /**
     * Default: klaim IDR draft standalone (tanpa uang muka). Karyawan dibuat bersama penempatan aktif.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'claim_number' => 'EXP-' . now()->format('Y') . '-' . strtoupper(Str::random(8)),
            'employee_id' => fn (): int => CashAdvanceFactory::employeeWithBranch()->id,
            'cash_advance_id' => null,
            'branch_id' => fn (array $attributes): ?int => Employment::query()
                ->where('employee_id', $attributes['employee_id'])
                ->where('is_current', true)
                ->value('branch_id'),
            'company_id' => fn (array $attributes): ?int => Branch::query()->whereKey($attributes['branch_id'])->value('company_id'),
            'department_id' => null,
            'claim_date' => now()->toDateString(),
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
            'total_amount' => '250000.00',
            'base_total_amount' => '250000.00',
            'excess_return_amount' => '0.00',
            'excess_reimburse_amount' => '0.00',
            'notes' => null,
            'status' => ExpenseClaim::STATUS_DRAFT,
            'created_by' => null,
            'approved_by' => null,
        ];
    }
}

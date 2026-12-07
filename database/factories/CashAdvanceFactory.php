<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\CashAdvance;
use App\Models\Employee;
use App\Models\Employment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CashAdvance>
 */
class CashAdvanceFactory extends Factory
{
    /**
     * Karyawan beserta penempatan aktif pada cabang (dipakai bersama oleh factory treasury).
     */
    public static function employeeWithBranch(?Branch $branch = null): Employee
    {
        $branch ??= Branch::factory()->create();

        $employee = Employee::factory()->create();

        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'is_current' => true,
        ]);

        return $employee;
    }

    /**
     * Default: uang muka IDR draft. Cabang diturunkan dari penempatan karyawan aktif.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'advance_number' => 'CA-' . now()->format('Y') . '-' . strtoupper(Str::random(8)),
            'employee_id' => fn (): int => self::employeeWithBranch()->id,
            'branch_id' => fn (array $attributes): ?int => Employment::query()
                ->where('employee_id', $attributes['employee_id'])
                ->where('is_current', true)
                ->value('branch_id'),
            'company_id' => fn (array $attributes): ?int => Branch::query()->whereKey($attributes['branch_id'])->value('company_id'),
            'department_id' => null,
            'request_date' => now()->toDateString(),
            'needed_date' => null,
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
            'amount' => '1000000.00',
            'base_amount' => '1000000.00',
            'settled_amount' => '0.00',
            'returned_amount' => '0.00',
            'purpose' => 'Biaya perjalanan dinas kunjungan pelanggan',
            'payment_account_id' => null,
            'status' => CashAdvance::STATUS_DRAFT,
            'created_by' => null,
            'approved_by' => null,
        ];
    }
}

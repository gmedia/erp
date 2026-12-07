<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollItem>
 */
class PayrollItemFactory extends Factory
{
    protected $model = PayrollItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payroll_run_id' => PayrollRun::factory(),
            'employee_id' => Employee::factory(),
            'branch_id' => Branch::factory(),
            'ptkp_status' => 'TK/0',
            'ter_category' => 'A',
            'tax_calculation_method' => 'gross',
            'npwp_masked' => '************5678',
            'nik_masked' => '************1234',
            'bank_name' => 'Bank Central Asia',
            'bank_account_holder' => 'Budi Santoso',
            'bank_account_last4' => '7890',
            'base_salary' => '8000000.00',
            'gross_income' => '8000000.00',
            'net_pay' => '8000000.00',
            'coretax_export_status' => 'pending',
        ];
    }
}

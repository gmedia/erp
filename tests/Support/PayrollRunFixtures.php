<?php

use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\EmployeeSalaryComponent;
use App\Models\Employment;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\User;
use Database\Factories\EmployeeHrProfileFactory;
use Database\Seeders\BpjsRateSeeder;
use Database\Seeders\PayrollComponentSeeder;
use Database\Seeders\Pph21TerSeeder;

/**
 * Fixture bersama tes payroll run (T3A-PR5a, #1055). Dimuat lewat require_once dari berkas tes.
 */

/**
 * Tarif PPh 21, BPJS, dan komponen gaji dimuat lewat seeder resmi (idempoten).
 */
function payrollRunSeedReferenceData(): void
{
    (new Pph21TerSeeder)->run();
    (new BpjsRateSeeder)->run();
    (new PayrollComponentSeeder)->run();
}

/**
 * Pengguna HR dengan izin tertentu; bila $branch diberikan, pengguna terikat cabang itu.
 *
 * @param  list<string>  $permissions
 */
function payrollRunActor(array $permissions, ?Branch $branch = null): User
{
    $user = createTestUserWithPermissions($permissions);

    if ($branch !== null) {
        Employment::factory()->withBranch($branch->id)->create([
            'employee_id' => $user->employee->id,
            'is_current' => true,
            'hire_date' => '2020-01-01',
        ]);
    }

    return $user;
}

/**
 * Karyawan bergaji tetap lengkap dengan penempatan, profil HR, dan komponen gaji pokok.
 *
 * @param  array<string, mixed>  $profile  override profil HR
 * @param  array<string, mixed>  $employment  override penempatan
 * @return array{employee: Employee, user: User, employment: Employment}
 */
function payrollRunEmployee(Branch $branch, string $salary = '8000000', array $profile = [], array $employment = [], ?string $name = null): array
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(array_filter([
        'user_id' => $user->id,
        'name' => $name,
    ]));

    $placement = Employment::factory()->withBranch($branch->id)->create(array_merge([
        'employee_id' => $employee->id,
        'department_id' => Department::factory()->create()->id,
        'is_current' => true,
        'hire_date' => '2025-01-01',
        'termination_date' => null,
    ], $employment));

    EmployeeHrProfile::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'company_id' => null,
        'ptkp_status' => 'TK/0',
        'tax_calculation_method' => 'gross',
        'jkk_risk_group' => 'low',
        ...EmployeeHrProfileFactory::piiColumns('bank_account_number', '1234567890'),
        ...EmployeeHrProfileFactory::piiColumns('nik', '3174012345678901'),
        ...EmployeeHrProfileFactory::piiColumns('npwp_16', '0123456789012345'),
    ], $profile));

    payrollRunSalary($employee, 'BASIC_SALARY', $salary);

    return ['employee' => $employee->fresh(), 'user' => $user, 'employment' => $placement];
}

function payrollRunSalary(Employee $employee, string $componentCode, string $amount): EmployeeSalaryComponent
{
    $component = PayrollComponent::query()->where('code', $componentCode)->firstOrFail();

    return EmployeeSalaryComponent::query()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'amount' => $amount,
        'effective_from' => '2025-01-01',
        'effective_to' => null,
        'is_active' => true,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function payrollRunDraft(Branch $branch, int $month = 3, array $overrides = []): PayrollRun
{
    return PayrollRun::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'period_year' => 2026,
        'period_month' => $month,
        'run_type' => PayrollRun::TYPE_REGULAR,
        'status' => PayrollRun::STATUS_DRAFT,
    ], $overrides));
}

/**
 * Item bulanan lampau (bulan reguler biasa, gaji 8.000.000 TK/0) untuk YTD Desember/terminasi.
 *
 * @param  array<string, mixed>  $overrides
 */
function payrollRunPriorItem(Branch $branch, Employee $employee, int $month, array $overrides = []): PayrollItem
{
    $run = payrollRunDraft($branch, $month, ['status' => PayrollRun::STATUS_PAID]);

    return PayrollItem::factory()->create(array_merge([
        'payroll_run_id' => $run->id,
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'gross_income' => '8000000.00',
        'non_taxable_allowances' => '0.00',
        'bpjs_jkk_employer' => '43200.00',
        'bpjs_jkm_employer' => '24000.00',
        'bpjs_jkn_employer' => '320000.00',
        'bpjs_jht_employee' => '160000.00',
        'bpjs_jp_employee' => '80000.00',
        'bpjs_jkn_employee' => '80000.00',
        'pph21_amount' => '125808.00',
        'net_pay' => '7554192.00',
    ], $overrides));
}

/**
 * Flow persetujuan payroll run dengan satu approver per langkah.
 *
 * @param  list<User>  $approvers
 */
function payrollRunApprovalFlow(array $approvers): ApprovalFlow
{
    $flow = ApprovalFlow::query()->create([
        'name' => 'Persetujuan Payroll ' . count($approvers) . ' Tahap',
        'code' => 'payroll_flow_' . random_int(1, 999999),
        'approvable_type' => PayrollRun::class,
        'is_active' => true,
    ]);

    foreach ($approvers as $index => $approver) {
        ApprovalFlowStep::query()->create([
            'approval_flow_id' => $flow->id,
            'step_order' => $index + 1,
            'name' => 'Langkah ' . ($index + 1),
            'approver_type' => 'user',
            'approver_user_id' => $approver->id,
        ]);
    }

    return $flow;
}

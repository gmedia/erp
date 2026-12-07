<?php

use App\Models\ApprovalFlow;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\EmployeeSalaryComponent;
use App\Models\Employment;
use App\Models\PayrollRun;
use App\Models\User;
use Database\Seeders\BpjsRateSeeder;
use Database\Seeders\PayrollComponentSeeder;
use Database\Seeders\PayrollSampleDataSeeder;
use Database\Seeders\Pph21TerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('hr');

function seedPayrollDemoPrerequisites(): Branch
{
    seed(Pph21TerSeeder::class);
    seed(BpjsRateSeeder::class);
    seed(PayrollComponentSeeder::class);

    User::factory()->create(['email' => 'manager.hr@example.com']);

    $branch = Branch::factory()->create();
    $employee = Employee::factory()->create(['employee_id' => 'EMP-000001', 'name' => 'Rina Kartika']);
    Employment::factory()->withBranch($branch->id)->create([
        'employee_id' => $employee->id,
        'is_current' => true,
        'salary' => '15000000.00',
        'hire_date' => '2023-01-01',
        'termination_date' => null,
    ]);

    return $branch;
}

it('menyemai profil, gaji, alur persetujuan, dan satu run terhitung secara idempoten', function () {
    $branch = seedPayrollDemoPrerequisites();

    seed(PayrollSampleDataSeeder::class);

    $run = PayrollRun::query()->where('branch_id', $branch->id)->firstOrFail();

    expect($run->status)->toBe(PayrollRun::STATUS_CALCULATED)
        ->and($run->employee_count)->toBe(1)
        ->and(bccomp((string) $run->total_net_pay, '0', 2))->toBe(1)
        ->and(EmployeeHrProfile::query()->count())->toBe(1)
        ->and(EmployeeSalaryComponent::query()->count())->toBe(3)
        ->and(ApprovalFlow::query()->where('code', 'persetujuan_payroll')->count())->toBe(1);

    seed(PayrollSampleDataSeeder::class);

    expect(PayrollRun::query()->count())->toBe(1)
        ->and(EmployeeHrProfile::query()->count())->toBe(1)
        ->and(EmployeeSalaryComponent::query()->count())->toBe(3)
        ->and(ApprovalFlow::query()->where('code', 'persetujuan_payroll')->count())->toBe(1);
});

it('tidak menaruh penanda demo atau merek pada data yang terlihat pengguna', function () {
    seedPayrollDemoPrerequisites();

    seed(PayrollSampleDataSeeder::class);

    $visible = PayrollRun::query()->pluck('notes')->all();
    $visible[] = ApprovalFlow::query()->where('code', 'persetujuan_payroll')->value('name');
    $visible[] = EmployeeHrProfile::query()->value('bank_account_holder');

    foreach ($visible as $value) {
        expect(strtolower((string) $value))
            ->not->toContain('sample')
            ->not->toContain('dummy')
            ->not->toContain('lorem')
            ->not->toContain('contoh')
            ->not->toContain('gmedia');
    }
});

it('dilewati tanpa error saat data referensi payroll belum ada', function () {
    seed(PayrollSampleDataSeeder::class);

    expect(PayrollRun::query()->count())->toBe(0);
});

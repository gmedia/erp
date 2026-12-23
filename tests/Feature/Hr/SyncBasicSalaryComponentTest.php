<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\PayrollComponent;
use App\Models\Position;
use App\Services\Hr\PayrollItemCalculator;
use Database\Seeders\PayrollComponentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class)->group('hr');

/*
 * Gaji pada formulir atau impor karyawan harus sama dengan komponen gaji pokok yang dihitung payroll (#1949).
 * Payroll menjumlahkan setiap komponen yang beririsan dengan bulannya, jadi rentangnya tidak boleh bertemu.
 */

beforeEach(function () {
    travelTo('2026-06-17 10:00:00');
    (new PayrollComponentSeeder)->run();

    $this->user = createTestUserWithPermissions(['employee', 'employee.create', 'employee.edit']);
    Sanctum::actingAs($this->user, ['*']);
});

function salarySyncHire(?int $salary, string $hireDate = '2024-02-12'): Employee
{
    $ulid = postJson('/api/employees', [
        'employee_id' => 'EMP-000101',
        'name' => 'Sari Wulandari',
        'email' => 'sari.wulandari@example.com',
        'current_employment' => [
            'department_id' => Department::factory()->create()->id,
            'position_id' => Position::factory()->create()->id,
            'branch_id' => Branch::factory()->create()->id,
            'company_id' => Company::query()->orderBy('id')->firstOrFail()->id,
            'salary' => $salary,
            'hire_date' => $hireDate,
            'employment_status' => 'regular',
        ],
    ])->assertCreated()->json('data.ulid');

    return Employee::query()->where('ulid', $ulid)->sole();
}

function salarySyncEdit(Employee $employee, array $employment): TestResponse
{
    return putJson("/api/employees/{$employee->ulid}", ['current_employment' => $employment])->assertOk();
}

/** @return list<array{0: string, 1: string, 2: string|null}> */
function salarySyncRows(Employee $employee): array
{
    return EmployeeSalaryComponent::query()->where('employee_id', $employee->id)->orderBy('effective_from')->get()
        ->map(fn (EmployeeSalaryComponent $row): array => [
            $row->amount,
            $row->effective_from->toDateString(),
            $row->effective_to?->toDateString(),
        ])->all();
}

test('karyawan baru langsung punya gaji pokok sejak tanggal masuk', function () {
    expect(salarySyncRows(salarySyncHire(8000000)))->toBe([['8000000.00', '2024-02-12', null]]);
});

test('kenaikan gaji berlaku sejak awal bulan ini dan rentang lama berakhir sebelum bulan itu', function () {
    $employee = salarySyncHire(8000000);

    salarySyncEdit($employee, ['salary' => 9000000]);

    expect(salarySyncRows($employee))->toBe([
        ['8000000.00', '2024-02-12', '2026-05-31'],
        ['9000000.00', '2026-06-01', null],
    ]);

    // Koreksi di bulan yang sama memperbaiki baris itu, bukan menambah baris ketiga.
    salarySyncEdit($employee, ['salary' => 9500000]);

    expect(salarySyncRows($employee))->toBe([
        ['8000000.00', '2024-02-12', '2026-05-31'],
        ['9500000.00', '2026-06-01', null],
    ]);
});

test('menyunting data lain atau mengosongkan gaji tidak menimpa gaji dari pengaturan penggajian', function () {
    $employee = salarySyncHire(8000000);
    EmployeeSalaryComponent::query()->where('employee_id', $employee->id)->update(['amount' => 12000000]);

    salarySyncEdit($employee, ['salary' => 8000000, 'termination_date' => '2026-12-31']);
    salarySyncEdit($employee, ['salary' => null]);

    expect(salarySyncRows($employee))->toBe([['12000000.00', '2024-02-12', null]]);
});

test('gaji yang baru diisi belakangan tetap berlaku sejak tanggal masuk', function () {
    $employee = salarySyncHire(null);
    expect(salarySyncRows($employee))->toBe([]);

    salarySyncEdit($employee, ['salary' => 8000000]);

    expect(salarySyncRows($employee))->toBe([['8000000.00', '2024-02-12', null]]);
});

test('kenaikan yang sudah dijadwalkan bulan depan tidak ikut berubah', function () {
    $employee = salarySyncHire(8000000);
    EmployeeSalaryComponent::query()->where('employee_id', $employee->id)->update(['effective_to' => '2026-06-30']);
    EmployeeSalaryComponent::query()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => PayrollComponent::query()->where('code', PayrollItemCalculator::BASIC_SALARY_CODE)->sole()->id,
        'amount' => 10000000,
        'effective_from' => '2026-07-01',
    ]);

    salarySyncEdit($employee, ['salary' => 8500000]);

    expect(salarySyncRows($employee))->toBe([
        ['8000000.00', '2024-02-12', '2026-05-31'],
        ['8500000.00', '2026-06-01', '2026-06-30'],
        ['10000000.00', '2026-07-01', null],
    ]);
});

test('impor karyawan mengisi gaji pokok dan impor ulang berkas yang sama tidak mengubahnya', function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    Department::factory()->create(['name' => 'Operasional']);
    Position::factory()->create(['name' => 'Staf']);
    Branch::factory()->create(['name' => 'Kantor Pusat']);

    $csv = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        'EMP-000102,Dimas Prakoso,dimas.prakoso@example.com,08123456789,Operasional,Staf,Kantor Pusat,7500000,2025-03-03,regular',
    ]);

    foreach ([1, 2] as $_) {
        postJson('/api/employees/import', [
            'upload_id' => completedChunkedUpload($this->user, 'import_spreadsheet', 'karyawan.csv', 'text/plain', $csv)->id,
        ])->assertOk()->assertJson(['imported' => 1, 'errors' => []]);
    }

    expect(salarySyncRows(Employee::query()->where('email', 'dimas.prakoso@example.com')->sole()))
        ->toBe([['7500000.00', '2025-03-03', null]]);
});

<?php

use App\Exports\EmployeeExport;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('employees');

function ecsEmployee(Company $company, array $attributes = [], array $employment = []): Employee
{
    $employee = Employee::factory()->create($attributes);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => null,
        ...$employment,
    ]);

    return $employee;
}

/**
 * @param  array<string, string>  $headers
 */
function ecsListedIds(string $query = '', array $headers = []): Collection
{
    return collect(getJson('/api/employees?per_page=100' . $query, $headers)->assertOk()->json('data'))->pluck('id');
}

/**
 * @param  array<int, array<string, string>>  $rows
 */
function ecsImport(User $user, array $rows): TestResponse
{
    $defaults = [
        'employee_id' => 'EMP-9001',
        'name' => 'Rina Kartika',
        'email' => 'rina.kartika@example.com',
        'phone' => '08123456789',
        'department' => 'Operasional',
        'position' => 'Staf Gudang',
        'branch' => 'Kantor Pusat',
        'company' => '',
        'salary' => '6500000',
        'hire_date' => '2024-01-02',
        'employment_status' => 'regular',
    ];
    $lines = array_map(fn (array $row): string => '"' . implode('","', [...$defaults, ...$row]) . '"', $rows);
    $csv = implode("\n", [implode(',', array_keys($defaults)), ...$lines]);

    return postJson('/api/employees/import', [
        'upload_id' => completedChunkedUpload($user, 'import_spreadsheet', 'karyawan.csv', 'text/plain', $csv)->id,
    ])->assertOk();
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create(['name' => 'PT Nusantara Timur']);
    $this->employeeA = ecsEmployee($this->companyA, ['name' => 'Sari Wulandari']);
    $this->employeeB = ecsEmployee($this->companyB, ['name' => 'Budi Santoso'], ['salary' => '7500000.00']);
});

describe('Daftar dan ekspor karyawan', function () {
    test('daftar dan pencarian hanya memuat perusahaan aktif', function () {
        Sanctum::actingAs(createCompanyUser($this->companyA, ['employee']));

        expect(ecsListedIds())->toContain($this->employeeA->id)->not->toContain($this->employeeB->id)
            ->and(ecsListedIds('&search=Budi Santoso'))->toBeEmpty()
            ->and(ecsListedIds('&search=Sari Wulandari')->all())->toBe([$this->employeeA->id]);
    });

    test('meminta perusahaan lain ditolak 403 tanpa view_all_companies', function () {
        Sanctum::actingAs(createCompanyUser($this->companyA, ['employee']));

        getJson('/api/employees', ['X-Company-Id' => (string) $this->companyB->id])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        getJson('/api/employees?company_id=' . $this->companyB->id)
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
        Sanctum::actingAs(createCompanyUser($this->companyA, ['employee', 'view_all_companies']));

        expect(ecsListedIds())->toContain($this->employeeA->id)->not->toContain($this->employeeB->id)
            ->and(ecsListedIds(headers: ['X-Company-Id' => (string) $this->companyB->id]))
            ->toContain($this->employeeB->id)->not->toContain($this->employeeA->id);
    });

    test('karyawan tanpa penempatan hanya terlihat dari perusahaan default', function () {
        $withoutEmployment = Employee::factory()->create();

        Sanctum::actingAs(createCompanyUser($this->companyA, ['employee']));
        expect(ecsListedIds())->toContain($withoutEmployment->id);

        Sanctum::actingAs(createCompanyUser($this->companyB, ['employee']));
        expect(ecsListedIds())->toContain($this->employeeB->id)->not->toContain($withoutEmployment->id);
    });

    test('ekspor gaji hanya memuat perusahaan aktif', function () {
        Excel::fake();
        Sanctum::actingAs(createCompanyUser($this->companyA, ['employee']));

        $filename = postJson('/api/employees/export', [])->assertOk()->json('filename');

        Excel::assertStored('exports/' . $filename, 'public', function (EmployeeExport $export): bool {
            $ids = $export->query()->pluck('employees.id');

            return $ids->contains($this->employeeA->id) && ! $ids->contains($this->employeeB->id);
        });
    });
});

describe('Satu karyawan', function () {
    test('karyawan perusahaan lain dijawab 404 sebelum validasi dan tidak berubah', function (string $method, string $suffix, array $payload) {
        $permission = Permission::firstOrCreate(['name' => 'employee'], ['display_name' => 'Employee']);
        $before = $this->employeeB->fresh()->getAttributes();
        Sanctum::actingAs(createCompanyUser($this->companyA, ['employee', 'employee.edit', 'employee.delete', 'user', 'user.edit']));

        $payload = $payload === ['permissions'] ? ['permissions' => [$permission->id]] : $payload;
        $this->json($method, "/api/employees/{$this->employeeB->getRouteKey()}{$suffix}", $payload)->assertNotFound();
        $this->json($method, "/api/employees/{$this->employeeB->id}{$suffix}", $payload)->assertNotFound();

        expect($this->employeeB->fresh()?->getAttributes())->toBe($before)
            ->and($this->employeeB->permissions()->count())->toBe(0);
    })->with([
        'detail' => ['GET', '', []],
        'ubah' => ['PUT', '', ['name' => 'Nama Diubah']],
        'ubah dengan data tidak valid' => ['PUT', '', ['name' => '']],
        'hapus' => ['DELETE', '', []],
        'lihat izin' => ['GET', '/permissions', []],
        'ubah izin' => ['POST', '/permissions', ['permissions']],
    ]);

    test('penempatan ke perusahaan lain ditolak 403 sebelum validasi', function () {
        $branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
        Sanctum::actingAs(createCompanyUser($this->companyA, ['employee', 'employee.create', 'employee.edit']));
        $count = Employee::query()->count();

        foreach ([['company_id' => $this->companyB->id], ['branch_id' => $branchB->id]] as $employment) {
            postJson('/api/employees', ['current_employment' => $employment])
                ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
            putJson("/api/employees/{$this->employeeA->getRouteKey()}", ['current_employment' => $employment])
                ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        }

        expect(Employee::query()->count())->toBe($count)
            ->and($this->employeeA->currentEmployment()->first()->company_id)->toBe($this->companyA->id)
            ->and($this->employeeA->currentEmployment()->first()->branch_id)->toBeNull();
    });

    test('pemegang view_all_companies boleh memindahkan karyawan antar perusahaan', function () {
        $branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
        Sanctum::actingAs(createCompanyUser($this->companyA, ['employee', 'employee.edit', 'view_all_companies']));

        putJson("/api/employees/{$this->employeeA->getRouteKey()}", [
            'current_employment' => ['company_id' => $this->companyB->id, 'branch_id' => $branchB->id],
        ])->assertOk();

        expect($this->employeeA->currentEmployment()->first()->company_id)->toBe($this->companyB->id);
    });
});

describe('Impor karyawan', function () {
    beforeEach(function () {
        config()->set('uploads.disk', 'local');
        config()->set('uploads.chunks_disk', 'local');
        Storage::fake('local');

        Department::factory()->create(['name' => 'Operasional']);
        Position::factory()->create(['name' => 'Staf Gudang']);
        $this->branchA = Branch::factory()->create(['name' => 'Kantor Pusat', 'company_id' => $this->companyA->id]);
        $this->branchB = Branch::factory()->create(['name' => 'Cabang Surabaya', 'company_id' => $this->companyB->id]);
    });

    test('baris dengan email atau NIK karyawan perusahaan lain ditolak tanpa mengubah datanya', function () {
        $before = $this->employeeB->fresh()->getAttributes();
        Sanctum::actingAs($user = createCompanyUser($this->companyA, ['employee', 'employee.create']));

        $response = ecsImport($user, [
            ['email' => $this->employeeB->email],
            ['employee_id' => $this->employeeB->employee_id],
        ]);

        expect($response->json('imported'))->toBe(0)
            ->and($response->json('errors'))->toHaveCount(2)
            ->and($this->employeeB->fresh()->getAttributes())->toBe($before)
            ->and($this->employeeB->currentEmployment()->first()->salary)->toEqual('7500000.00')
            ->and(Employee::query()->where('name', 'Rina Kartika')->exists())->toBeFalse();
    });

    test('nama cabang dan perusahaan lain tidak dikenali', function () {
        Sanctum::actingAs($user = createCompanyUser($this->companyA, ['employee', 'employee.create']));

        $response = ecsImport($user, [
            ['branch' => 'Cabang Surabaya'],
            ['email' => 'dewi.lestari@example.com', 'company' => $this->companyB->name],
        ]);

        expect($response->json('imported'))->toBe(0)
            ->and(collect($response->json('errors'))->pluck('field')->all())->toBe(['branch', 'company']);
    });

    test('tanpa kolom company, penempatan memakai perusahaan aktif', function () {
        Sanctum::actingAs($user = createCompanyUser($this->companyB, ['employee', 'employee.create']));

        expect(ecsImport($user, [['branch' => 'Cabang Surabaya']])->json('errors'))->toBe([]);

        $employment = Employee::query()->where('email', 'rina.kartika@example.com')->firstOrFail()->currentEmployment;
        expect($employment->company_id)->toBe($this->companyB->id)
            ->and($employment->branch_id)->toBe($this->branchB->id);
    });

    test('pemegang view_all_companies mengimpor ke perusahaan pada kolom company, walau nama cabangnya sama', function () {
        $sameName = Branch::factory()->create(['name' => 'Cabang Gresik', 'company_id' => $this->companyB->id]);
        Branch::factory()->create(['name' => 'Cabang Gresik', 'company_id' => $this->companyA->id]);
        Sanctum::actingAs($user = createCompanyUser($this->companyA, ['employee', 'employee.create', 'view_all_companies']));

        $response = ecsImport($user, [
            ['branch' => 'Cabang Gresik', 'company' => $this->companyB->name],
            ['email' => 'dewi.lestari@example.com', 'employee_id' => 'EMP-9002', 'branch' => 'Cabang Surabaya', 'company' => $this->companyA->name],
        ]);

        $employment = Employee::query()->where('email', 'rina.kartika@example.com')->firstOrFail()->currentEmployment;
        expect($response->json('imported'))->toBe(1)
            ->and($response->json('errors'))->toHaveCount(1)
            ->and($employment->company_id)->toBe($this->companyB->id)
            ->and($employment->branch_id)->toBe($sameName->id)
            ->and(Employee::query()->where('email', 'dewi.lestari@example.com')->exists())->toBeFalse();
    });
});

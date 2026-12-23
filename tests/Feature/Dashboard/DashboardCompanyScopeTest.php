<?php

use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('dashboard');

/**
 * Pelanggan, pemasok, dan aset milik $branch; karyawan ditambah terpisah karena pengguna uji juga karyawan.
 */
function dcsSeed(Branch $branch, int $customers, int $suppliers, int $assets): void
{
    $owner = ['company_id' => $branch->company_id, 'branch_id' => $branch->id];

    Customer::factory()->count($customers)->create($owner);
    Supplier::factory()->count($suppliers)->create($owner);
    Asset::factory()->count($assets)->create([...$owner, 'employee_id' => null, 'supplier_id' => null]);
}

function dcsEmployees(Branch $branch, int $count): void
{
    Employee::factory()->count($count)->create()->each(fn (Employee $employee) => Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
    ]));
}

/**
 * @param  array<string, string>  $headers
 * @return array{customers: int, employees: int, suppliers: int, assets: int}
 */
function dcsTotals(array $headers = []): array
{
    return getJson('/api/dashboard', $headers)->assertOk()->json('data.totals');
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);

    dcsSeed($this->branchA, customers: 1, suppliers: 2, assets: 3);
    dcsSeed($this->branchB, customers: 4, suppliers: 5, assets: 6);
    dcsEmployees($this->branchA, 2);
    dcsEmployees($this->branchB, 7);
});

test('semua angka hanya menghitung perusahaan aktif', function () {
    // Karyawan bertambah satu: pengguna yang sedang masuk.
    Sanctum::actingAs(createCompanyUser($this->companyA));
    expect(dcsTotals())->toBe(['customers' => 1, 'employees' => 3, 'suppliers' => 2, 'assets' => 3]);

    Sanctum::actingAs(createCompanyUser($this->companyB));
    expect(dcsTotals())->toBe(['customers' => 4, 'employees' => 8, 'suppliers' => 5, 'assets' => 6]);
});

test('pemegang view_all_companies melihat angka perusahaan yang dipilih', function () {
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(createCompanyUser($this->companyA, ['view_all_companies']));
    expect(dcsTotals())->toBe(['customers' => 1, 'employees' => 3, 'suppliers' => 2, 'assets' => 3])
        ->and(dcsTotals($companyB))->toBe(['customers' => 4, 'employees' => 7, 'suppliers' => 5, 'assets' => 6]);

    Sanctum::actingAs(createCompanyUser($this->companyA));
    getJson('/api/dashboard', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('data lama tanpa perusahaan dihitung di perusahaan default', function () {
    Customer::query()->where('company_id', $this->companyB->id)->update(['company_id' => null]);
    Supplier::query()->where('company_id', $this->companyB->id)->update(['company_id' => null]);
    Asset::query()->where('company_id', $this->companyB->id)->update(['company_id' => null]);
    Employee::factory()->create();

    Sanctum::actingAs(createCompanyUser($this->companyA));
    expect(dcsTotals())->toBe(['customers' => 5, 'employees' => 4, 'suppliers' => 7, 'assets' => 9]);

    Sanctum::actingAs(createCompanyUser($this->companyB));
    expect(dcsTotals())->toBe(['customers' => 0, 'employees' => 8, 'suppliers' => 0, 'assets' => 0]);
});

test('batas cabang tetap berlaku di dalam perusahaan', function () {
    $otherBranchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    dcsSeed($otherBranchA, customers: 8, suppliers: 8, assets: 8);
    dcsEmployees($otherBranchA, 8);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, []));
    expect(dcsTotals())->toBe(['customers' => 1, 'employees' => 3, 'suppliers' => 2, 'assets' => 3]);
});

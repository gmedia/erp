<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\VehicleDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('vehicle-loans');

/**
 * Karyawan dengan penempatan aktif di $company, dan penempatan lama di $formerCompany bila diisi.
 */
function vdcsEmployee(Company $company, ?Company $formerCompany = null): Employee
{
    $employee = Employee::factory()->create();

    if ($formerCompany !== null) {
        Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $formerCompany->id, 'is_current' => false]);
    }

    Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $company->id]);

    return $employee;
}

/**
 * @return array<string, mixed>
 */
function vdcsPayload(mixed $employeeId): array
{
    return ['employee_id' => $employeeId, 'license_number' => 'SIM-B-2024-00123', 'license_type' => 'B', 'is_active' => true];
}

/**
 * @param  array<string, string>  $headers
 */
function vdcsListedIds(array $headers = []): Collection
{
    return collect(getJson('/api/vehicle-drivers', $headers)->assertOk()->json('data'))->pluck('id')->sort()->values();
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->driverA = VehicleDriver::factory()->create(['employee_id' => vdcsEmployee($this->companyA)->id]);
    $this->driverB = VehicleDriver::factory()->create(['employee_id' => vdcsEmployee($this->companyB)->id]);
});

test('daftar dan detail pengemudi memakai perusahaan yang sama', function () {
    $movedToA = VehicleDriver::factory()->create(['employee_id' => vdcsEmployee($this->companyA, $this->companyB)->id]);
    $movedToB = VehicleDriver::factory()->create(['employee_id' => vdcsEmployee($this->companyB, $this->companyA)->id]);
    $withoutEmployment = VehicleDriver::factory()->create();
    $drivers = VehicleDriver::query()->orderBy('id')->get();

    foreach ([
        [$this->companyA, [$this->driverA->id, $movedToA->id, $withoutEmployment->id]],
        [$this->companyB, [$this->driverB->id, $movedToB->id]],
    ] as [$company, $expected]) {
        Sanctum::actingAs(createCompanyUser($company, ['vehicle_loan.master']));
        $readable = $drivers->filter(fn (VehicleDriver $driver): bool => getJson("/api/vehicle-drivers/{$driver->ulid}")->isOk());

        expect(vdcsListedIds()->all())->toBe($expected)
            ->and($readable->pluck('id')->values()->all())->toBe($expected);
    }
});

test('pemegang view_all_companies melihat dan mengelola pengemudi perusahaan yang dipilih saja', function () {
    $headers = ['X-Company-Id' => (string) $this->companyB->id];
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master', 'view_all_companies']));

    expect(vdcsListedIds()->all())->toBe([$this->driverA->id])
        ->and(vdcsListedIds($headers)->all())->toBe([$this->driverB->id]);

    getJson("/api/vehicle-drivers/{$this->driverB->ulid}")->assertForbidden();
    getJson("/api/vehicle-drivers/{$this->driverB->ulid}", $headers)->assertOk();
    getJson("/api/vehicle-drivers/{$this->driverA->ulid}", $headers)->assertForbidden();
    postJson('/api/vehicle-drivers', vdcsPayload(vdcsEmployee($this->companyB)->id), $headers)->assertCreated();
});

test('pengemudi perusahaan lain tidak bisa dibaca, diubah, atau dihapus', function () {
    $before = $this->driverB->fresh()->getAttributes();
    $path = "/api/vehicle-drivers/{$this->driverB->ulid}";
    $valid = vdcsPayload(vdcsEmployee($this->companyA)->id);
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master']));

    foreach ([getJson($path), putJson($path, $valid), putJson($path, []), deleteJson($path)] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->driverB->fresh()?->getAttributes())->toBe($before);
});

test('karyawan perusahaan lain tidak bisa dijadikan pengemudi', function () {
    $employeeB = vdcsEmployee($this->companyB);
    $before = $this->driverA->fresh()->getAttributes();
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master']));

    foreach ([
        postJson('/api/vehicle-drivers', vdcsPayload($employeeB->id)),
        postJson('/api/vehicle-drivers', ['employee_id' => $employeeB->id, 'license_expiry' => '2020-01-01']),
        putJson("/api/vehicle-drivers/{$this->driverA->ulid}", vdcsPayload($employeeB->id)),
    ] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(VehicleDriver::query()->where('employee_id', $employeeB->id)->exists())->toBeFalse()
        ->and($this->driverA->fresh()->getAttributes())->toBe($before);
});

test('karyawan perusahaan sendiri bisa dijadikan pengemudi dan respons memakai karyawan yang baru', function () {
    $employee = vdcsEmployee($this->companyA);
    $replacement = vdcsEmployee($this->companyA);
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master']));

    $ulid = postJson('/api/vehicle-drivers', vdcsPayload($employee->id))->assertCreated()->json('data.ulid');

    putJson("/api/vehicle-drivers/{$ulid}", vdcsPayload($replacement->id))
        ->assertOk()
        ->assertJsonPath('data.employee_name', $replacement->name);
});

test('id karyawan perusahaan lain yang berbentuk tidak wajar ditolak, id yang tidak ada dijawab validasi', function () {
    $employeeB = vdcsEmployee($this->companyB);
    Sanctum::actingAs(createCompanyUser($this->companyA, ['vehicle_loan.master']));

    $path = "/api/vehicle-drivers/{$this->driverA->ulid}";

    // MariaDB membaca "05" dan "5.0" sebagai 5, jadi bentuk ini tidak boleh melewati pemeriksaan perusahaan.
    foreach (['0' . $employeeB->id, $employeeB->id . '.0', [$employeeB->id]] as $employeeId) {
        postJson('/api/vehicle-drivers', vdcsPayload($employeeId))->assertForbidden();
        putJson($path, vdcsPayload($employeeId))->assertForbidden();
    }

    postJson('/api/vehicle-drivers', vdcsPayload(999999))->assertUnprocessable()->assertJsonValidationErrors('employee_id');
    putJson($path, vdcsPayload(999999))->assertUnprocessable()->assertJsonValidationErrors('employee_id');

    expect(VehicleDriver::query()->where('employee_id', $employeeB->id)->exists())->toBeFalse();
});

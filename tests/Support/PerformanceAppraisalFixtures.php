<?php

use App\Models\AppraisalCycle;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use App\Models\Employment;
use App\Models\KpiIndicator;
use App\Models\Permission;
use App\Models\User;

// Fixture bersama penilaian kinerja (T6D-PR3, #1393). Dimuat via tests/Pest.php agar dapat dipakai
// PerformanceAppraisalTest.php dan PerformanceAppraisalCoverageTest.php tanpa definisi ganda.

/**
 * Izin penilaian penuh (baca + tulis + hapus) untuk pengguna HR.
 *
 * @return list<string>
 */
function appraisalFullPermissions(): array
{
    return [
        'performance',
        'performance.cycle.create', 'performance.cycle.edit', 'performance.cycle.delete',
        'performance.appraisal.create', 'performance.appraisal.edit', 'performance.appraisal.delete',
        'performance.indicator.create', 'performance.indicator.edit', 'performance.indicator.delete',
    ];
}

/**
 * Pengguna dengan karyawan terhubung dan penempatan di perusahaan default (atau $company bila diberikan).
 *
 * @param  list<string>  $permissions
 */
function appraisalUser(array $permissions = [], ?Company $company = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    // Tanpa perusahaan eksplisit, cabang mengikuti default factory (bukan null) agar penempatan valid.
    $branch = Branch::factory()->create($company !== null ? ['company_id' => $company->id] : []);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
    ]);

    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Cabang tempat pengguna ditempatkan. Siklus/penilaian dibuat di cabang ini agar sesuai cakupan
 * cabang pengguna (pengguna ber-cabang tidak boleh bertindak atas siklus perusahaan-wide).
 */
function appraisalUserBranchId(User $user): int
{
    return (int) $user->employee->currentEmployment->branch_id;
}

/**
 * Siklus di cabang tempat $actor ditempatkan (cakupan cabang pengguna ber-cabang terpenuhi).
 *
 * @param  array<string, mixed>  $attributes
 */
function appraisalCycleFor(User $actor, array $attributes = []): AppraisalCycle
{
    // Nama unik per siklus: indeks (company_id, name, period_start) menolak duplikat, dan factory
    // memakai nama berbasis tahun acak sehingga dua siklus default bisa bertabrakan.
    $unique = (string) str()->ulid();

    return AppraisalCycle::factory()->create([
        'branch_id' => appraisalUserBranchId($actor),
        'name' => 'Siklus ' . $unique,
        ...$attributes,
    ]);
}

/**
 * Indikator aktif dengan bobot tertentu pada perusahaan default.
 */
function appraisalIndicator(string $weight, string $code): KpiIndicator
{
    return KpiIndicator::factory()->create(['weight' => $weight, 'code' => $code]);
}

/**
 * Penilaian karyawan (status draft) pada siklus, dengan karyawan yang punya akun user bila diberikan.
 */
function appraisalFor(AppraisalCycle $cycle, ?User $employeeUser = null, ?User $reviewer = null): EmployeeAppraisal
{
    // Satu user hanya boleh punya satu karyawan (employees.user_id unik): pakai karyawan yang sudah ada.
    $employee = $employeeUser !== null
        ? Employee::query()->where('user_id', $employeeUser->id)->firstOrFail()
        : Employee::factory()->create();

    // Cabang penilaian mengikuti siklusnya, selaras dengan jalur create produksi (EmployeeAppraisalController::store).
    return EmployeeAppraisal::factory()->create([
        'company_id' => $cycle->company_id,
        'branch_id' => $cycle->branch_id,
        'appraisal_cycle_id' => $cycle->id,
        'employee_id' => $employee->id,
        'reviewer_user_id' => $reviewer?->id,
    ]);
}

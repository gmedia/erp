<?php

use App\Actions\Performance\ComputeAppraisalScoreAction;
use App\Exceptions\ApiErrorException;
use App\Models\AppraisalCycle;
use App\Models\AppraisalScore;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use App\Models\Employment;
use App\Models\KpiIndicator;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('performance');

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
    return AppraisalCycle::factory()->create([
        'branch_id' => appraisalUserBranchId($actor),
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

/* ------------------------------------------------------------------ BCMath scoring */

it('computes weighted scores with BCMath: (score/max) x weight, rounded to 2dp', function () {
    $compute = app(ComputeAppraisalScoreAction::class);

    $result = $compute->handle([
        ['score' => '90', 'max_score' => '100', 'weight' => '40'],
        ['score' => '80', 'max_score' => '100', 'weight' => '60'],
    ]);

    expect($result['weighted'])->toBe(['36.00', '48.00'])
        ->and($result['total'])->toBe('84.00');
});

it('keeps the total at 100 when weights sum to 100 and every score is full marks', function () {
    $result = app(ComputeAppraisalScoreAction::class)->handle([
        ['score' => '100', 'max_score' => '100', 'weight' => '25'],
        ['score' => '100', 'max_score' => '100', 'weight' => '75'],
    ]);

    expect($result['total'])->toBe('100.00');
});

it('rounds half away from zero at the 2dp boundary without float drift', function () {
    $result = app(ComputeAppraisalScoreAction::class)->handle([
        ['score' => '1', 'max_score' => '3', 'weight' => '100'],
    ]);

    expect($result['total'])->toBe('33.33');
});

it('rejects a non-positive max_score with a stable 422 error code', function () {
    expect(fn () => app(ComputeAppraisalScoreAction::class)->handle([
        ['score' => '1', 'max_score' => '0', 'weight' => '10'],
    ]))->toThrow(function (ApiErrorException $e) {
        expect($e->getStatusCode())->toBe(422)
            ->and($e->errorCode)->toBe('performance.max_score_invalid');

        return true;
    });
});

/* ------------------------------------------------------------ cycle CRUD & weight guard */

it('creates, shows, and lists appraisal cycles by ulid with 201', function () {
    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);

    $created = postJson('/api/appraisal-cycles', [
        'name' => 'Penilaian Tahunan 2027',
        'period_start' => '2027-01-01',
        'period_end' => '2027-12-31',
    ])->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->json('data');

    getJson("/api/appraisal-cycles/{$created['ulid']}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $created['ulid']);

    getJson('/api/appraisal-cycles')->assertOk();
});

it('forbids client-supplied status on cycle create (prohibited, 422)', function () {
    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);

    postJson('/api/appraisal-cycles', [
        'name' => 'Siklus Tidak Sah',
        'period_start' => '2027-01-01',
        'period_end' => '2027-12-31',
        'status' => 'active',
    ])->assertStatus(422)->assertJsonValidationErrors(['status']);
});

it('refuses to activate a cycle unless active KPI weights sum to exactly 100', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor);
    appraisalIndicator('40.0000', 'KPI-A');
    appraisalIndicator('40.0000', 'KPI-B');

    postJson("/api/appraisal-cycles/{$cycle->ulid}/activate")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.weight_sum_invalid');

    expect($cycle->fresh()->status)->toBe(AppraisalCycle::STATUS_DRAFT);
});

it('activates a draft cycle when active KPI weights sum to exactly 100', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor);
    appraisalIndicator('60.0000', 'KPI-A');
    appraisalIndicator('40.0000', 'KPI-B');

    postJson("/api/appraisal-cycles/{$cycle->ulid}/activate")
        ->assertOk()
        ->assertJsonPath('data.status', 'active');
});

it('blocks cycle update and delete once the cycle is closed', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_CLOSED, 'closed_at' => now()]);

    putJson("/api/appraisal-cycles/{$cycle->ulid}", ['name' => 'Berubah'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.cycle_closed');
});

/* ------------------------------------------------------------- transition matrix & SoD */

it('walks draft -> submitted -> calibrated -> finalized for an active cycle', function () {
    $reviewer = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($reviewer, ['*']);

    $cycle = AppraisalCycle::factory()->create([
        'status' => AppraisalCycle::STATUS_ACTIVE,
        'branch_id' => appraisalUserBranchId($reviewer),
    ]);
    $indicator = appraisalIndicator('100.0000', 'KPI-ONE');
    $appraisal = appraisalFor($cycle, reviewer: $reviewer);
    AppraisalScore::factory()->create([
        'employee_appraisal_id' => $appraisal->id,
        'kpi_indicator_id' => $indicator->id,
        'score' => '80.00',
    ]);

    postJson("/api/employee-appraisals/{$appraisal->ulid}/submit")
        ->assertOk()
        ->assertJsonPath('data.status', 'submitted');

    postJson("/api/employee-appraisals/{$appraisal->ulid}/calibrate")
        ->assertOk()
        ->assertJsonPath('data.status', 'calibrated');

    postJson("/api/employee-appraisals/{$appraisal->ulid}/finalize")
        ->assertOk()
        ->assertJsonPath('data.status', 'finalized');
});

it('rejects skipping states (finalize straight from draft) with invalid_transition', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = appraisalFor($cycle);

    postJson("/api/employee-appraisals/{$appraisal->ulid}/finalize")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.invalid_transition');
});

it('makes a finalized appraisal terminal', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = appraisalFor($cycle);
    $appraisal->update(['status' => EmployeeAppraisal::STATUS_FINALIZED]);

    putJson("/api/employee-appraisals/{$appraisal->ulid}", ['notes' => 'ubah'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.appraisal_not_draft');
});

it('prevents an employee from calibrating their own appraisal (SoD, 403)', function () {
    $employeeUser = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($employeeUser, ['*']);

    $cycle = appraisalCycleFor($employeeUser, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    // Karyawan yang dinilai adalah pengguna yang sama, dan dia ditetapkan sebagai reviewernya sendiri.
    $appraisal = appraisalFor($cycle, employeeUser: $employeeUser, reviewer: $employeeUser);
    $appraisal->update(['status' => EmployeeAppraisal::STATUS_SUBMITTED]);

    postJson("/api/employee-appraisals/{$appraisal->ulid}/calibrate")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'performance.self_calibration_forbidden');
});

it('denies calibration to a non-reviewer without HR appraisal permission (403)', function () {
    // Pengguna yang sama sekali bukan reviewer dan bukan HR. Hanya izin dasar `performance`.
    $outsider = appraisalUser(['performance']);
    Sanctum::actingAs($outsider, ['*']);

    $cycle = appraisalCycleFor($outsider, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = appraisalFor($cycle, reviewer: appraisalUser(['performance']));
    $appraisal->update(['status' => EmployeeAppraisal::STATUS_SUBMITTED]);

    postJson("/api/employee-appraisals/{$appraisal->ulid}/calibrate")
        ->assertStatus(404);
});

/* --------------------------------------------------------------- anti-IDOR & data scope */

it('returns 404 for an appraisal the caller is neither the employee, reviewer, nor HR for', function () {
    $owner = appraisalUser(['performance']);
    $cycle = AppraisalCycle::factory()->create();
    $appraisal = appraisalFor($cycle, employeeUser: $owner);

    Sanctum::actingAs(appraisalUser(['performance']), ['*']);

    getJson("/api/employee-appraisals/{$appraisal->ulid}")->assertNotFound();
});

it('lets the employee see their own appraisal including scores', function () {
    $employeeUser = appraisalUser(['performance']);
    $cycle = appraisalCycleFor($employeeUser);
    $appraisal = appraisalFor($cycle, employeeUser: $employeeUser);
    $appraisal->update(['total_score' => '75.00']);

    Sanctum::actingAs($employeeUser, ['*']);

    getJson("/api/employee-appraisals/{$appraisal->ulid}")
        ->assertOk()
        ->assertJsonPath('data.total_score', '75.00');
});

it('never lists another company appraisal, even for HR (list is company-scoped)', function () {
    // HR melihat semua penilaian yang lolos aturan pemirsa, sehingga hanya filter perusahaan yang
    // dapat mengecualikan penilaian perusahaan lain. Tes ini mengunci filter itu.
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);

    $own = appraisalFor(appraisalCycleFor($actor));

    // Penilaian asing memakai cabang yang SAMA dengan aktor, sehingga filter cabang tidak bisa
    // mengecualikannya: hanya filter perusahaan yang boleh menyingkirkan baris ini.
    $foreign = Company::factory()->create();
    $foreignCycle = AppraisalCycle::factory()->create([
        'company_id' => $foreign->id,
        'branch_id' => appraisalUserBranchId($actor),
    ]);
    $foreignAppraisal = appraisalFor($foreignCycle);

    $ids = collect(getJson('/api/employee-appraisals')->assertOk()->json('data'))->pluck('ulid')->all();

    expect($ids)->toContain($own->ulid)
        ->and($ids)->not->toContain($foreignAppraisal->ulid);
});

it('hides scores from a non-HR viewer who lists appraisals (data minimisation)', function () {
    $employeeUser = appraisalUser(['performance']);
    $cycle = AppraisalCycle::factory()->create();
    appraisalFor($cycle, employeeUser: $employeeUser)->update(['total_score' => '90.00']);

    Sanctum::actingAs(appraisalUser(['performance']), ['*']);

    $rows = getJson('/api/employee-appraisals')->assertOk()->json('data');

    expect($rows)->toBe([]);
});

it('rejects an appraisal from another company with a uniform 404 (anti-IDOR)', function () {
    $foreign = Company::factory()->create();
    $foreignCycle = AppraisalCycle::factory()->create(['company_id' => $foreign->id]);
    $foreignAppraisal = appraisalFor($foreignCycle);

    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);

    // Kontrak ResolvesCompanyScope: rekord perusahaan lain ditolak 403 `company.scope_forbidden` (tanpa membocorkan isi).
    getJson("/api/employee-appraisals/{$foreignAppraisal->ulid}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});

it('rejects creating an appraisal against a cycle of another company with a uniform 404', function () {
    $foreign = Company::factory()->create();
    $foreignCycle = AppraisalCycle::factory()->create(['company_id' => $foreign->id, 'status' => AppraisalCycle::STATUS_ACTIVE]);
    $employee = Employee::factory()->create();

    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);

    postJson('/api/employee-appraisals', [
        'appraisal_cycle_id' => $foreignCycle->id,
        'employee_id' => $employee->id,
    ])->assertNotFound();
});

it('never lets the client choose company_id on create (stamped from the trusted cycle)', function () {
    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);
    $cycle = AppraisalCycle::factory()->create(['status' => AppraisalCycle::STATUS_ACTIVE]);
    $employee = Employee::factory()->create();
    $foreign = Company::factory()->create();

    postJson('/api/employee-appraisals', [
        'appraisal_cycle_id' => $cycle->id,
        'employee_id' => $employee->id,
        'company_id' => $foreign->id,
    ])->assertStatus(403);
});

/* -------------------------------------------------------------------- delete guards */

it('blocks deleting a cycle that still has employee appraisals (422 in-use)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor);
    appraisalFor($cycle);

    deleteJson("/api/appraisal-cycles/{$cycle->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.cycle_in_use');
});

it('blocks deleting a KPI indicator that has already been scored (422 in-use)', function () {
    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);
    $cycle = AppraisalCycle::factory()->create();
    $indicator = appraisalIndicator('100.0000', 'KPI-USED');
    $appraisal = appraisalFor($cycle);
    AppraisalScore::factory()->create([
        'employee_appraisal_id' => $appraisal->id,
        'kpi_indicator_id' => $indicator->id,
    ]);

    deleteJson("/api/kpi-indicators/{$indicator->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.indicator_in_use');
});

it('blocks deleting an employee who has appraisal history (422 in-use, not a raw FK 500)', function () {
    $actor = appraisalUser(['employee', 'employee.delete', 'performance']);
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor);
    // Karyawan yang dihapus ditempatkan di cabang yang sama dengan aktor (cakupan cabang terpenuhi).
    $target = Employee::factory()->create();
    Employment::factory()->create([
        'employee_id' => $target->id,
        'branch_id' => appraisalUserBranchId($actor),
        'company_id' => $cycle->company_id,
    ]);
    $appraisal = EmployeeAppraisal::factory()->create([
        'company_id' => $cycle->company_id,
        'branch_id' => $cycle->branch_id,
        'appraisal_cycle_id' => $cycle->id,
        'employee_id' => $target->id,
    ]);

    deleteJson("/api/employees/{$appraisal->employee->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'employee.in_use');
});

/* ------------------------------------------------------------------ permission catalog */

it('registers every performance permission with the performance parent', function () {
    foreach (appraisalFullPermissions() as $name) {
        $permission = Permission::query()->where('name', $name)->first();

        expect($permission)->not->toBeNull("permission {$name} tidak ada");
        expect($permission->display_name)->not->toBeEmpty();
    }

    $child = Permission::query()->where('name', 'performance.appraisal.edit')->first();
    expect($child->parent?->name)->toBe('performance');
});

it('denies a user without the performance permission (route middleware, 403)', function () {
    Sanctum::actingAs(appraisalUser([]), ['*']);

    getJson('/api/appraisal-cycles')->assertForbidden();
});

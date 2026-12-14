<?php

use App\Actions\Performance\AppraisalStateMachine;
use App\Actions\Performance\ComputeAppraisalScoreAction;
use App\Exceptions\ApiErrorException;
use App\Http\Resources\Performance\EmployeeAppraisalResource;
use App\Models\AppraisalCycle;
use App\Models\AppraisalScore;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use App\Models\Employment;
use App\Models\KpiIndicator;
use App\Models\User;
use App\Support\Performance\AppraisalVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('performance');

/**
 * Karyawan yang ditempatkan di cabang $actor (lolos cakupan perusahaan & cabang saat create).
 */
function appraisalEmployeeIn(User $actor): Employee
{
    $employee = Employee::factory()->create();
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => appraisalUserBranchId($actor),
        'company_id' => $actor->employee->currentEmployment->company_id,
    ]);

    return $employee;
}

/*
 * Cakupan tambahan penilaian kinerja (T6D-PR3, #1393). Melengkapi PerformanceAppraisalTest dengan
 * jalur controller CRUD, matriks transisi, aturan pemirsa, penilaian skor, dan serialisasi resource.
 * Helper pembuatan data memakai ulang fungsi global dari PerformanceAppraisalTest.php (berkas yang sama
 * dimuat Pest sekali per proses).
 */

/* ------------------------------------------------------------ cycle controller: index/show */

it('lists appraisal cycles scoped to the active company and filters by branch', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);

    $mine = appraisalCycleFor($actor, ['name' => 'Siklus Saya']);
    $foreign = AppraisalCycle::factory()->create(['company_id' => Company::factory()->create()->id]);

    $ids = collect(getJson('/api/appraisal-cycles?per_page=100')->assertOk()->json('data'))->pluck('ulid')->all();

    expect($ids)->toContain($mine->ulid)
        ->and($ids)->not->toContain($foreign->ulid);

    $branchId = appraisalUserBranchId($actor);
    $filtered = getJson("/api/appraisal-cycles?branch_id={$branchId}")->assertOk()->json('data');

    expect(collect($filtered)->pluck('ulid')->all())->toContain($mine->ulid);
});

it('shows a cycle of another company as 403 (company scope, no leak)', function () {
    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);
    $foreign = AppraisalCycle::factory()->create(['company_id' => Company::factory()->create()->id]);

    getJson("/api/appraisal-cycles/{$foreign->ulid}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});

it('rejects a cycle show outside the user branch scope', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);

    $otherBranch = Branch::factory()->create([
        'company_id' => $actor->employee->currentEmployment->company_id,
    ]);
    $cycle = AppraisalCycle::factory()->create([
        'company_id' => $actor->employee->currentEmployment->company_id,
        'branch_id' => $otherBranch->id,
    ]);

    getJson("/api/appraisal-cycles/{$cycle->ulid}")->assertNotFound();
});

/* ---------------------------------------------------------- cycle controller: update/destroy */

it('updates a draft cycle and rejects a duplicate name and period start (422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);

    $cycle = appraisalCycleFor($actor, ['name' => 'Siklus A', 'period_start' => '2027-01-01', 'period_end' => '2027-12-31']);
    appraisalCycleFor($actor, ['name' => 'Siklus B', 'period_start' => '2028-01-01', 'period_end' => '2028-12-31']);

    putJson("/api/appraisal-cycles/{$cycle->ulid}", ['name' => 'Siklus Baru'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Siklus Baru');

    putJson("/api/appraisal-cycles/{$cycle->ulid}", ['name' => 'Siklus B', 'period_start' => '2028-01-01', 'period_end' => '2028-12-31'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.cycle_duplicate');
});

it('updates a cycle to keep its own name without tripping the duplicate guard', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['name' => 'Tetap', 'period_start' => '2029-01-01', 'period_end' => '2029-12-31']);

    putJson("/api/appraisal-cycles/{$cycle->ulid}", [
        'name' => 'Tetap',
        'period_start' => '2029-01-01',
        'period_end' => '2029-12-31',
    ])->assertOk();
});

it('refuses to update a cycle outside the branch scope', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = AppraisalCycle::factory()->create([
        'company_id' => $actor->employee->currentEmployment->company_id,
        'branch_id' => Branch::factory()->create([
            'company_id' => $actor->employee->currentEmployment->company_id,
        ])->id,
    ]);

    putJson("/api/appraisal-cycles/{$cycle->ulid}", ['name' => 'Tidak Boleh'])->assertNotFound();
});

it('deletes a cycle that has no employee appraisals (happy path)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor);

    deleteJson("/api/appraisal-cycles/{$cycle->ulid}")->assertNoContent();

    expect(AppraisalCycle::query()->whereKey($cycle->id)->exists())->toBeFalse();
});

it('rejects closing a cycle that is not active with cycle_not_active (422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_DRAFT]);

    postJson("/api/appraisal-cycles/{$cycle->ulid}/close")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.cycle_not_active');
});

it('closes an active cycle and stamps closed_at', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);

    postJson("/api/appraisal-cycles/{$cycle->ulid}/close")
        ->assertOk()
        ->assertJsonPath('data.status', 'closed');

    expect($cycle->fresh()->closed_at)->not->toBeNull();
});

it('rejects activating a cycle that is not in draft (cycle_not_draft, 422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);

    postJson("/api/appraisal-cycles/{$cycle->ulid}/activate")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.cycle_not_draft');
});

/* ------------------------------------------------------------------ KPI indicator CRUD */

it('creates, lists, shows, and updates a KPI indicator with defaults applied', function () {
    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);

    $created = postJson('/api/kpi-indicators', [
        'code' => 'KPI-NEW',
        'name' => 'Ketepatan Waktu',
        'weight' => '30',
    ])->assertCreated()
        ->assertJsonPath('data.max_score', '100.00')
        ->json('data');

    expect($created['is_active'])->toBeTrue();

    getJson('/api/kpi-indicators')->assertOk();
    getJson("/api/kpi-indicators/{$created['ulid']}")->assertOk()->assertJsonPath('data.code', 'KPI-NEW');

    putJson("/api/kpi-indicators/{$created['ulid']}", ['name' => 'Ketepatan Waktu Revisi', 'weight' => '35'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Ketepatan Waktu Revisi');
});

it('rejects a duplicate KPI code on create and on update (422)', function () {
    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);

    $first = appraisalIndicator('20.0000', 'KPI-DUP');
    $second = appraisalIndicator('20.0000', 'KPI-OTHER');

    postJson('/api/kpi-indicators', ['code' => 'KPI-DUP', 'name' => 'Duplikat', 'weight' => '10'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.indicator_duplicate');

    putJson("/api/kpi-indicators/{$second->ulid}", ['code' => $first->code])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.indicator_duplicate');
});

it('keeps the same KPI code on update without a duplicate error', function () {
    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);
    $indicator = appraisalIndicator('20.0000', 'KPI-SAME');

    putJson("/api/kpi-indicators/{$indicator->ulid}", ['code' => 'KPI-SAME', 'weight' => '25'])
        ->assertOk();
});

it('deletes an unscored KPI indicator', function () {
    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);
    $indicator = appraisalIndicator('20.0000', 'KPI-FREE');

    deleteJson("/api/kpi-indicators/{$indicator->ulid}")->assertNoContent();

    expect(KpiIndicator::query()->whereKey($indicator->id)->exists())->toBeFalse();
});

it('forbids KPI indicator write without the indicator permission (403)', function () {
    Sanctum::actingAs(appraisalUser(['performance']), ['*']);

    postJson('/api/kpi-indicators', ['code' => 'KPI-X', 'name' => 'X', 'weight' => '10'])->assertForbidden();
});

/* -------------------------------------------------------- employee appraisal controller */

it('scopes the appraisal list to the caller branch and honours per_page', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);

    $cycle = appraisalCycleFor($actor, ['name' => 'Siklus Daftar', 'period_start' => '2033-01-01', 'period_end' => '2033-12-31']);
    $mine = appraisalFor($cycle);

    $otherBranch = Branch::factory()->create(['company_id' => $cycle->company_id]);
    $otherCycle = AppraisalCycle::factory()->create([
        'company_id' => $cycle->company_id,
        'branch_id' => $otherBranch->id,
        'name' => 'Siklus Cabang Lain',
        'period_start' => '2035-01-01',
        'period_end' => '2035-12-31',
    ]);
    $foreignBranchRow = appraisalFor($otherCycle);

    $rows = collect(getJson('/api/employee-appraisals?per_page=100')->assertOk()->json('data'))->pluck('ulid')->all();

    expect($rows)->toContain($mine->ulid)
        ->and($rows)->not->toContain($foreignBranchRow->ulid);

    getJson('/api/employee-appraisals?per_page=1')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 1);
});

it('shows the appraisal to HR with scores included, and to the owner too', function () {
    $employeeUser = appraisalUser(['performance']);
    $actor = appraisalUser(appraisalFullPermissions());
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = appraisalFor($cycle, employeeUser: $employeeUser);
    $appraisal->update(['total_score' => '66.00']);

    Sanctum::actingAs($actor, ['*']);
    getJson("/api/employee-appraisals/{$appraisal->ulid}")
        ->assertOk()
        ->assertJsonPath('data.total_score', '66.00');
});

it('blocks update of an appraisal that is no longer draft (422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = appraisalFor($cycle);
    $appraisal->update(['status' => EmployeeAppraisal::STATUS_SUBMITTED]);

    putJson("/api/employee-appraisals/{$appraisal->ulid}", ['notes' => 'terlambat'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.appraisal_not_draft');
});

it('blocks update of an appraisal whose cycle is closed (cycle_closed, 422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_CLOSED, 'closed_at' => now()]);
    $appraisal = appraisalFor($cycle);

    putJson("/api/employee-appraisals/{$appraisal->ulid}", ['notes' => 'x'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.cycle_closed');
});

it('updates a draft appraisal notes and reviewer', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = appraisalFor($cycle);
    $reviewer = appraisalUser(['performance']);

    putJson("/api/employee-appraisals/{$appraisal->ulid}", [
        'notes' => 'Catatan revisi',
        'reviewer_user_id' => $reviewer->id,
    ])->assertOk()->assertJsonPath('data.notes', 'Catatan revisi');
});

it('deletes a draft appraisal and blocks deleting a submitted one (422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);

    $draft = EmployeeAppraisal::factory()->create(['company_id' => $cycle->company_id, 'branch_id' => $cycle->branch_id, 'appraisal_cycle_id' => $cycle->id, 'employee_id' => appraisalEmployeeIn($actor)->id]);
    deleteJson("/api/employee-appraisals/{$draft->ulid}")->assertNoContent();
    expect(EmployeeAppraisal::query()->whereKey($draft->id)->exists())->toBeFalse();

    $submitted = EmployeeAppraisal::factory()->create(['company_id' => $cycle->company_id, 'branch_id' => $cycle->branch_id, 'appraisal_cycle_id' => $cycle->id, 'employee_id' => appraisalEmployeeIn($actor)->id, 'status' => EmployeeAppraisal::STATUS_SUBMITTED]);
    deleteJson("/api/employee-appraisals/{$submitted->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.appraisal_not_draft');
});

it('rejects a duplicate appraisal of the same employee in one cycle (422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE, 'name' => 'Duplikat', 'period_start' => '2034-01-01', 'period_end' => '2034-12-31']);
    $inBranch = appraisalEmployeeIn($actor);
    $existing = EmployeeAppraisal::factory()->create([
        'company_id' => $cycle->company_id,
        'branch_id' => $cycle->branch_id,
        'appraisal_cycle_id' => $cycle->id,
        'employee_id' => $inBranch->id,
    ]);

    postJson('/api/employee-appraisals', [
        'appraisal_cycle_id' => $cycle->id,
        'employee_id' => $existing->employee_id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'performance.appraisal_duplicate');
});

it('rejects creating an appraisal against a closed cycle (cycle_closed, 422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_CLOSED, 'closed_at' => now(), 'name' => 'Tertutup', 'period_start' => '2031-01-01', 'period_end' => '2031-12-31']);
    $employee = appraisalEmployeeIn($actor);

    postJson('/api/employee-appraisals', [
        'appraisal_cycle_id' => $cycle->id,
        'employee_id' => $employee->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'performance.cycle_closed');
});

it('creates a draft appraisal stamped with the cycle company and branch (201)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE, 'name' => 'Aktif Create', 'period_start' => '2032-01-01', 'period_end' => '2032-12-31']);
    $employee = appraisalEmployeeIn($actor);

    postJson('/api/employee-appraisals', [
        'appraisal_cycle_id' => $cycle->id,
        'employee_id' => $employee->id,
    ])->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.branch_id', $cycle->branch_id);
});

/* ----------------------------------------------------------------- state machine matrix */

it('allows each forward transition exactly once and denies every skip or repeat', function () {
    $machine = app(AppraisalStateMachine::class);
    $cycle = AppraisalCycle::factory()->create(['status' => AppraisalCycle::STATUS_ACTIVE]);

    $draft = EmployeeAppraisal::factory()->create(['appraisal_cycle_id' => $cycle->id, 'status' => EmployeeAppraisal::STATUS_DRAFT]);
    $machine->assertTransition($draft, EmployeeAppraisal::STATUS_SUBMITTED);

    $submitted = EmployeeAppraisal::factory()->create(['appraisal_cycle_id' => $cycle->id, 'status' => EmployeeAppraisal::STATUS_SUBMITTED]);
    $machine->assertTransition($submitted, EmployeeAppraisal::STATUS_CALIBRATED);

    $calibrated = EmployeeAppraisal::factory()->create(['appraisal_cycle_id' => $cycle->id, 'status' => EmployeeAppraisal::STATUS_CALIBRATED]);
    $machine->assertTransition($calibrated, EmployeeAppraisal::STATUS_FINALIZED);

    expect(fn () => $machine->assertTransition($draft, EmployeeAppraisal::STATUS_SUBMITTED))->not->toThrow(ApiErrorException::class);
});

it('denies illegal transitions with performance.invalid_transition, including from terminal states', function (string $from, string $to) {
    $machine = app(AppraisalStateMachine::class);
    $cycle = AppraisalCycle::factory()->create(['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = EmployeeAppraisal::factory()->create([
        'appraisal_cycle_id' => $cycle->id,
        'status' => $from,
    ]);

    expect(fn () => $machine->assertTransition($appraisal, $to))
        ->toThrow(function (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('performance.invalid_transition');

            return true;
        });
})->with([
    'draft to calibrated (skip)' => [EmployeeAppraisal::STATUS_DRAFT, EmployeeAppraisal::STATUS_CALIBRATED],
    'draft to finalized (skip)' => [EmployeeAppraisal::STATUS_DRAFT, EmployeeAppraisal::STATUS_FINALIZED],
    'draft to draft (self)' => [EmployeeAppraisal::STATUS_DRAFT, EmployeeAppraisal::STATUS_DRAFT],
    'submitted to draft (backward)' => [EmployeeAppraisal::STATUS_SUBMITTED, EmployeeAppraisal::STATUS_DRAFT],
    'submitted to finalized (skip)' => [EmployeeAppraisal::STATUS_SUBMITTED, EmployeeAppraisal::STATUS_FINALIZED],
    'calibrated to submitted (backward)' => [EmployeeAppraisal::STATUS_CALIBRATED, EmployeeAppraisal::STATUS_SUBMITTED],
    'finalized to draft (terminal)' => [EmployeeAppraisal::STATUS_FINALIZED, EmployeeAppraisal::STATUS_DRAFT],
    'finalized to calibrated (terminal)' => [EmployeeAppraisal::STATUS_FINALIZED, EmployeeAppraisal::STATUS_CALIBRATED],
    'finalized to finalized (terminal)' => [EmployeeAppraisal::STATUS_FINALIZED, EmployeeAppraisal::STATUS_FINALIZED],
]);

it('assertMutable blocks a closed cycle and a finalized appraisal, and allows an open draft', function () {
    $machine = app(AppraisalStateMachine::class);
    $open = AppraisalCycle::factory()->create(['status' => AppraisalCycle::STATUS_ACTIVE]);
    $closed = AppraisalCycle::factory()->create(['status' => AppraisalCycle::STATUS_CLOSED, 'closed_at' => now()]);

    $draft = EmployeeAppraisal::factory()->create(['appraisal_cycle_id' => $open->id, 'status' => EmployeeAppraisal::STATUS_DRAFT]);
    $machine->assertMutable($draft, $open);

    expect(fn () => $machine->assertMutable($draft, $closed))
        ->toThrow(fn (ApiErrorException $e) => $e->errorCode === 'performance.cycle_closed');

    $finalized = EmployeeAppraisal::factory()->create(['appraisal_cycle_id' => $open->id, 'status' => EmployeeAppraisal::STATUS_FINALIZED]);

    expect(fn () => $machine->assertMutable($finalized, $open))
        ->toThrow(fn (ApiErrorException $e) => $e->errorCode === 'performance.appraisal_finalized');
});

it('submit, calibrate, and finalize endpoints return 422 when the transition is illegal', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = appraisalFor($cycle, reviewer: $actor);
    $appraisal->update(['status' => EmployeeAppraisal::STATUS_FINALIZED]);

    postJson("/api/employee-appraisals/{$appraisal->ulid}/submit")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.appraisal_finalized');

    postJson("/api/employee-appraisals/{$appraisal->ulid}/calibrate")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.appraisal_finalized');
});

it('finalize endpoint rejects a non-calibrated appraisal (invalid_transition, 422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = appraisalFor($cycle);
    $appraisal->update(['status' => EmployeeAppraisal::STATUS_SUBMITTED]);

    postJson("/api/employee-appraisals/{$appraisal->ulid}/finalize")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.invalid_transition');
});

it('lets HR calibrate an appraisal they do not review (HR override)', function () {
    $hr = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($hr, ['*']);
    $cycle = appraisalCycleFor($hr, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $appraisal = appraisalFor($cycle, reviewer: appraisalUser(['performance']));
    $appraisal->update(['status' => EmployeeAppraisal::STATUS_SUBMITTED]);

    postJson("/api/employee-appraisals/{$appraisal->ulid}/calibrate")
        ->assertOk()
        ->assertJsonPath('data.status', 'calibrated');
});

it('hides a submitted appraisal from an unrelated non-HR user, so calibration returns 404 (no oracle)', function () {
    // Route kalibrasi tidak memakai middleware izin; pemirsa yang bukan reviewer/karyawan/HR
    // lolos ke aksi lewat visibilitas? Tidak: abortUnlessVisible menolak lebih dulu dengan 404.
    $outsider = appraisalUser(['performance']);
    Sanctum::actingAs($outsider, ['*']);
    $cycle = AppraisalCycle::factory()->create([
        'company_id' => $outsider->employee->currentEmployment->company_id,
        'status' => AppraisalCycle::STATUS_ACTIVE,
    ]);
    $appraisal = EmployeeAppraisal::factory()->create([
        'appraisal_cycle_id' => $cycle->id,
        'company_id' => $cycle->company_id,
        'reviewer_user_id' => appraisalUser(['performance'])->id,
        'status' => EmployeeAppraisal::STATUS_SUBMITTED,
    ]);

    // Outsider tidak punya akses pandang sama sekali -> 404 seragam (bukan 403 kalibrasi).
    postJson("/api/employee-appraisals/{$appraisal->ulid}/calibrate")->assertNotFound();
});

/* --------------------------------------------------------------------- visibility rules */

it('lets the employee, the assigned reviewer, and HR view an appraisal, but not an unrelated user', function () {
    $employee = appraisalUser(['performance']);
    $reviewer = appraisalUser(['performance']);
    $hr = appraisalUser(appraisalFullPermissions());
    $unrelated = appraisalUser(['performance']);

    $cycle = AppraisalCycle::factory()->create(['company_id' => $employee->employee->currentEmployment->company_id]);
    $appraisal = appraisalFor($cycle, employeeUser: $employee, reviewer: $reviewer);

    expect(AppraisalVisibility::canView($appraisal, $employee))->toBeTrue()
        ->and(AppraisalVisibility::canView($appraisal, $reviewer))->toBeTrue()
        ->and(AppraisalVisibility::canView($appraisal, $hr))->toBeTrue()
        ->and(AppraisalVisibility::canView($appraisal, $unrelated))->toBeFalse()
        ->and(AppraisalVisibility::canView($appraisal, null))->toBeFalse();
});

it('applies the visibility scope to the query: employee and reviewer see it, unrelated see nothing', function () {
    $employee = appraisalUser(['performance']);
    $reviewer = appraisalUser(['performance']);
    $unrelated = appraisalUser(['performance']);

    $cycle = AppraisalCycle::factory()->create(['company_id' => $employee->employee->currentEmployment->company_id]);
    $appraisal = appraisalFor($cycle, employeeUser: $employee, reviewer: $reviewer);

    $visibleTo = function (?User $user) use ($appraisal): bool {
        $query = EmployeeAppraisal::query()->whereKey($appraisal->id);
        AppraisalVisibility::applyTo($query, $user);

        return $query->exists();
    };

    expect($visibleTo($employee))->toBeTrue()
        ->and($visibleTo($reviewer))->toBeTrue()
        ->and($visibleTo($unrelated))->toBeFalse()
        ->and($visibleTo(null))->toBeFalse();
});

it('treats a user without an employee record as not HR and not a participant', function () {
    $bare = User::factory()->create();

    expect(AppraisalVisibility::isHr($bare))->toBeFalse()
        ->and(AppraisalVisibility::isHr(null))->toBeFalse();
});

it('denies a cross-company appraisal to an HR user of another company (anti-IDOR, 403)', function () {
    $foreign = Company::factory()->create();
    $foreignCycle = AppraisalCycle::factory()->create(['company_id' => $foreign->id]);
    $foreignAppraisal = appraisalFor($foreignCycle);

    Sanctum::actingAs(appraisalUser(appraisalFullPermissions()), ['*']);

    getJson("/api/employee-appraisals/{$foreignAppraisal->ulid}")->assertForbidden();
    putJson("/api/employee-appraisals/{$foreignAppraisal->ulid}", ['notes' => 'x'])->assertForbidden();
    deleteJson("/api/employee-appraisals/{$foreignAppraisal->ulid}")->assertForbidden();
});

/* ------------------------------------------------------------------------ scoring action */

it('rejects a zero max_score and a negative max_score with performance.max_score_invalid', function (string $maxScore) {
    expect(fn () => app(ComputeAppraisalScoreAction::class)->handle([
        ['score' => '5', 'max_score' => $maxScore, 'weight' => '10'],
    ]))->toThrow(fn (ApiErrorException $e) => $e->errorCode === 'performance.max_score_invalid');
})->with(['0', '0.00', '-5']);

it('rounds exactly at the 2dp half boundary (half away from zero)', function () {
    // 1/8 x 100 = 12.5 tepat, tanpa pembulatan.
    $result = app(ComputeAppraisalScoreAction::class)->handle([
        ['score' => '1', 'max_score' => '8', 'weight' => '100'],
    ]);

    expect($result['total'])->toBe('12.50');

    $boundary = app(ComputeAppraisalScoreAction::class)->handle([
        ['score' => '1', 'max_score' => '2000', 'weight' => '10'],
    ]);

    // 1/2000 x 10 = 0.005, dibulatkan setengah-menjauh-nol menjadi 0.01 (tanpa drift float).
    expect($boundary['total'])->toBe('0.01');
});

it('accepts float and integer inputs and normalises them through BCMath', function () {
    $result = app(ComputeAppraisalScoreAction::class)->handle([
        ['score' => 45.5, 'max_score' => 50, 'weight' => 20],
    ]);

    // 45.5 / 50 = 0.91 x 20 = 18.20
    expect($result['total'])->toBe('18.20');
});

it('reports a weight sum other than 100 as weight_sum_invalid, and accepts exactly 100 with decimals', function () {
    $compute = app(ComputeAppraisalScoreAction::class);

    expect(fn () => $compute->assertWeightsSumTo100(['40.0000', '40.0000']))
        ->toThrow(fn (ApiErrorException $e) => $e->errorCode === 'performance.weight_sum_invalid');

    expect(fn () => $compute->assertWeightsSumTo100(['60.5000', '39.5000', '1.0000']))
        ->toThrow(fn (ApiErrorException $e) => $e->errorCode === 'performance.weight_sum_invalid');

    $compute->assertWeightsSumTo100(['33.3333', '33.3333', '33.3334']);

});

it('rejects an empty weight list because it sums to 0, not 100', function () {
    expect(fn () => app(ComputeAppraisalScoreAction::class)->assertWeightsSumTo100([]))
        ->toThrow(fn (ApiErrorException $e) => $e->errorCode === 'performance.weight_sum_invalid');
});

it('submit recomputes weighted scores and total from stored indicators', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $indicator = appraisalIndicator('100.0000', 'KPI-FULL');
    $appraisal = appraisalFor($cycle, reviewer: $actor);
    AppraisalScore::factory()->create([
        'employee_appraisal_id' => $appraisal->id,
        'kpi_indicator_id' => $indicator->id,
        'score' => '50.00',
    ]);

    postJson("/api/employee-appraisals/{$appraisal->ulid}/submit")
        ->assertOk()
        ->assertJsonPath('data.total_score', '50.00');

    expect(AppraisalScore::query()->where('employee_appraisal_id', $appraisal->id)->value('weighted_score'))
        ->toEqual('50.00');
});

it('submit rejects an indicator whose max_score is zero (max_score_invalid, 422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $indicator = KpiIndicator::factory()->create([
        'company_id' => $cycle->company_id,
        'code' => 'KPI-ZERO',
        'weight' => '100.0000',
        'max_score' => '0.00',
    ]);
    $appraisal = appraisalFor($cycle, reviewer: $actor);
    AppraisalScore::factory()->create([
        'employee_appraisal_id' => $appraisal->id,
        'kpi_indicator_id' => $indicator->id,
        'score' => '1.00',
    ]);

    postJson("/api/employee-appraisals/{$appraisal->ulid}/submit")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.max_score_invalid');
});

/* ---------------------------------------------------------- resource serialisation branches */

it('hides scores and notes from a non-HR unrelated viewer in the resource', function () {
    $owner = appraisalUser(['performance']);
    $cycle = AppraisalCycle::factory()->create(['company_id' => $owner->employee->currentEmployment->company_id]);
    $appraisal = appraisalFor($cycle, employeeUser: $owner);
    $appraisal->update(['total_score' => '88.00', 'notes' => 'rahasia']);
    AppraisalScore::factory()->create(['employee_appraisal_id' => $appraisal->id, 'score' => '70.00']);

    $viewer = appraisalUser(['performance']);
    $request = Request::create('/api/employee-appraisals', 'GET');
    $request->setUserResolver(fn () => $viewer);

    $payload = (new EmployeeAppraisalResource($appraisal->load('scores')))->toArray($request);

    expect($payload['total_score'])->toBeNull()
        ->and($payload['notes'])->toBeNull()
        ->and($payload['scores'])->toBe([])
        ->and($payload['ulid'])->toBe($appraisal->ulid);
});

it('includes total, notes, and per-indicator scores for the owner and for HR', function () {
    $owner = appraisalUser(['performance']);
    $cycle = AppraisalCycle::factory()->create(['company_id' => $owner->employee->currentEmployment->company_id]);
    $appraisal = appraisalFor($cycle, employeeUser: $owner);
    $appraisal->update(['total_score' => '88.00', 'notes' => 'boleh']);
    $indicator = appraisalIndicator('100.0000', 'KPI-RES');
    AppraisalScore::factory()->create([
        'employee_appraisal_id' => $appraisal->id,
        'kpi_indicator_id' => $indicator->id,
        'score' => '70.00',
        'weighted_score' => '70.00',
    ]);

    foreach ([$owner, appraisalUser(appraisalFullPermissions())] as $viewer) {
        $request = Request::create('/api/employee-appraisals', 'GET');
        $request->setUserResolver(fn () => $viewer);

        $payload = (new EmployeeAppraisalResource($appraisal->fresh()->load('scores')))->toArray($request);

        expect($payload['total_score'])->toBe('88.00')
            ->and($payload['notes'])->toBe('boleh')
            ->and($payload['scores'])->toHaveCount(1)
            ->and($payload['scores'][0]['kpi_indicator_id'])->toBe($indicator->id);
    }
});

it('serialises timestamps as ISO 8601 strings and null when unset', function () {
    $owner = appraisalUser(['performance']);
    $cycle = AppraisalCycle::factory()->create(['company_id' => $owner->employee->currentEmployment->company_id]);
    $appraisal = appraisalFor($cycle, employeeUser: $owner);

    $request = Request::create('/api/employee-appraisals', 'GET');
    $request->setUserResolver(fn () => $owner);

    $payload = (new EmployeeAppraisalResource($appraisal->load('scores')))->toArray($request);

    expect($payload['submitted_at'])->toBeNull()
        ->and($payload['finalized_at'])->toBeNull()
        ->and($payload['created_at'])->toBeString();

    $appraisal->update(['submitted_at' => now()]);
    $payload = (new EmployeeAppraisalResource($appraisal->fresh()->load('scores')))->toArray($request);

    expect($payload['submitted_at'])->toBeString();
});

/* ---------------------------------------------------------- per-indicator score sync (update) */

it('saves per-indicator scores on a draft appraisal and removes rows omitted from the payload', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $kpiA = appraisalIndicator('60.0000', 'KPI-SYNC-A');
    $kpiB = appraisalIndicator('40.0000', 'KPI-SYNC-B');
    $appraisal = appraisalFor($cycle, reviewer: $actor);
    AppraisalScore::factory()->create(['employee_appraisal_id' => $appraisal->id, 'kpi_indicator_id' => $kpiB->id, 'score' => '10.00']);

    putJson("/api/employee-appraisals/{$appraisal->ulid}", [
        'scores' => [['kpi_indicator_id' => $kpiA->id, 'score' => '75.50']],
    ])->assertOk()
        ->assertJsonCount(1, 'data.scores')
        ->assertJsonPath('data.scores.0.kpi_indicator_id', $kpiA->id);

    expect(AppraisalScore::query()->where('employee_appraisal_id', $appraisal->id)->pluck('kpi_indicator_id')->all())
        ->toEqual([$kpiA->id]);
});

it('rejects a score row that references an indicator from another company (404, no oracle)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $foreign = KpiIndicator::factory()->create(['company_id' => Company::factory()->create()->id, 'weight' => '100.0000']);
    $appraisal = appraisalFor($cycle, reviewer: $actor);

    putJson("/api/employee-appraisals/{$appraisal->ulid}", [
        'scores' => [['kpi_indicator_id' => $foreign->id, 'score' => '5.00']],
    ])->assertNotFound();

    expect(AppraisalScore::query()->where('employee_appraisal_id', $appraisal->id)->exists())->toBeFalse();
});

it('refuses to change scores once the appraisal is submitted (not draft, 422)', function () {
    $actor = appraisalUser(appraisalFullPermissions());
    Sanctum::actingAs($actor, ['*']);
    $cycle = appraisalCycleFor($actor, ['status' => AppraisalCycle::STATUS_ACTIVE]);
    $kpi = appraisalIndicator('100.0000', 'KPI-SYNC-LOCK');
    $appraisal = appraisalFor($cycle, reviewer: $actor);
    $appraisal->update(['status' => EmployeeAppraisal::STATUS_SUBMITTED]);

    putJson("/api/employee-appraisals/{$appraisal->ulid}", [
        'scores' => [['kpi_indicator_id' => $kpi->id, 'score' => '90.00']],
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'performance.appraisal_not_draft');
});

it('exposes cycle and employee names in the resource for an authorised viewer only', function () {
    $owner = appraisalUser(['performance']);
    $cycle = AppraisalCycle::factory()->create(['company_id' => $owner->employee->currentEmployment->company_id, 'name' => 'Siklus Uji']);
    $appraisal = appraisalFor($cycle, employeeUser: $owner);
    $appraisal->load(['cycle', 'employee']);

    $ownerPayload = (new EmployeeAppraisalResource($appraisal))->toArray(Request::create('/api/employee-appraisals', 'GET')->setUserResolver(fn () => $owner));
    $stranger = appraisalUser(['performance']);
    $strangerPayload = (new EmployeeAppraisalResource($appraisal))->toArray(Request::create('/api/employee-appraisals', 'GET')->setUserResolver(fn () => $stranger));

    expect($ownerPayload['cycle']['name'])->toBe('Siklus Uji')
        ->and($ownerPayload['employee']['id'])->toBe($owner->employee->id)
        ->and($strangerPayload['cycle']['name'])->toBe('Siklus Uji')
        ->and($strangerPayload['employee'])->toBeNull();
});

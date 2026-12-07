<?php

use App\Events\ApprovalRequestApproved;
use App\Exceptions\ApiErrorException;
use App\Listeners\MirrorOvertimeApprovalStatus;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\OvertimeRateConfig;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Services\Hr\OvertimeMultiplierCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('hr');

/**
 * Regresi untuk 7 blocker review PR #1045 (#1044). Setiap tes mandiri:
 * menyiapkan datanya sendiri dan tidak bergantung pada tes lain.
 */

/**
 * Satu tarif tier per baris, berlaku sepanjang 2024-2030.
 *
 * @param  list<array{0: int, 1: int|null, 2: string}>  $tiers
 */
function reviewSeedTiers(string $dayType, array $tiers): void
{
    foreach ($tiers as [$from, $to, $multiplier]) {
        OvertimeRateConfig::factory()->create([
            'day_type' => $dayType,
            'hour_tier_from' => $from,
            'hour_tier_to' => $to,
            'multiplier' => $multiplier,
            'effective_from' => '2024-01-01',
            'effective_to' => '2030-12-31',
        ]);
    }
}

function reviewWeekend5DayFullTiers(): void
{
    reviewSeedTiers('weekend_5day', [
        [1, 8, '2.00'],
        [9, 9, '3.00'],
        [10, null, '4.00'],
    ]);
}

function reviewWorkdayFullTiers(): void
{
    reviewSeedTiers('workday', [
        [1, 1, '1.50'],
        [2, null, '2.00'],
    ]);
}

/**
 * @return array{user: User, employee: Employee, branch: Branch}
 */
function reviewActor(array $permissions, ?Branch $branch = null): array
{
    $branch ??= Branch::factory()->create();
    $user = createTestUserWithPermissions($permissions);
    $employee = $user->employee;

    Employment::factory()
        ->withBranch($branch->id)
        ->create(['employee_id' => $employee->id, 'is_current' => true]);

    return ['user' => $user, 'employee' => $employee->fresh(), 'branch' => $branch];
}

/* -------------------------------------------------------------------------- */
/* B1 — Presisi BCMath & celah tier */
/* -------------------------------------------------------------------------- */

it('B1: 10 menit @1.50 menghasilkan 0.25 (pembulatan half-up skala 2)', function () {
    reviewWorkdayFullTiers();

    $result = app(OvertimeMultiplierCalculator::class)->calculate(
        CarbonImmutable::parse('2026-12-07'), '17:00', '17:10', false, 'workday',
    );

    expect($result['multiplier_hours'])->toBe('0.25');
});

it('B1: 20 menit @1.50 menghasilkan 0.50', function () {
    reviewWorkdayFullTiers();

    $result = app(OvertimeMultiplierCalculator::class)->calculate(
        CarbonImmutable::parse('2026-12-07'), '17:00', '17:20', false, 'workday',
    );

    expect($result['multiplier_hours'])->toBe('0.50');
});

it('B1: 40 menit @1.50 menghasilkan 1.00', function () {
    reviewWorkdayFullTiers();

    $result = app(OvertimeMultiplierCalculator::class)->calculate(
        CarbonImmutable::parse('2026-12-07'), '17:00', '17:40', false, 'workday',
    );

    expect($result['multiplier_hours'])->toBe('1.00');
});

it('B1: 8 jam 40 menit weekend_5day menghasilkan 18.00', function () {
    reviewWeekend5DayFullTiers();

    // 8j x2.00 = 16.00 ; 40m (0.6667j) x3.00 = 2.00 ; total 18.00
    $result = app(OvertimeMultiplierCalculator::class)->calculate(
        CarbonImmutable::parse('2026-12-05'), '08:00', '16:40', false, 'weekend_5day',
    );

    expect($result['duration_minutes'])->toBe(520)
        ->and($result['multiplier_hours'])->toBe('18.00');
});

it('B1: konfigurasi tier bolong (tier atas hilang) melempar 422 hr.overtime_rate_not_configured', function () {
    // Hanya tier 1 (1-8 jam). Durasi 10 jam punya porsi tier 9-10 tanpa tarif.
    reviewSeedTiers('weekend_5day', [[1, 8, '2.00']]);

    expect(fn () => app(OvertimeMultiplierCalculator::class)->calculate(
        CarbonImmutable::parse('2026-12-05'), '08:00', '18:00', false, 'weekend_5day',
    ))->toThrow(ApiErrorException::class);
});

it('B1: konfigurasi tier parsial (tier awal hilang) melempar 422', function () {
    // Tier 1 tidak ada; durasi 1 jam tidak tercakup.
    reviewSeedTiers('workday', [[2, null, '2.00']]);

    expect(fn () => app(OvertimeMultiplierCalculator::class)->calculate(
        CarbonImmutable::parse('2026-12-07'), '17:00', '18:00', false, 'workday',
    ))->toThrow(ApiErrorException::class);
});

/* -------------------------------------------------------------------------- */
/* B2 — ApprovalFlow multi-tahap & cancel */
/* -------------------------------------------------------------------------- */

it('B2: approve langsung ditolak 422 saat ApprovalRequest multi-tahap masih in_progress', function () {
    reviewWorkdayFullTiers();

    $branch = Branch::factory()->create();
    $creator = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create']);
    $approver = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.approve']);

    $overtime = OvertimeRequest::factory()->create([
        'branch_id' => $branch->id,
        'created_by' => $creator->id,
        'status' => OvertimeRequest::STATUS_PENDING_APPROVAL,
    ]);

    ApprovalRequest::factory()->create([
        'approvable_type' => OvertimeRequest::class,
        'approvable_id' => $overtime->id,
        'status' => 'in_progress',
    ]);

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/overtime-requests/{$overtime->ulid}/approve")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_invalid_status_transition');

    expect($overtime->fresh()->status)->toBe(OvertimeRequest::STATUS_PENDING_APPROVAL);
});

it('B2: reject langsung ditolak 422 saat ApprovalRequest multi-tahap masih in_progress', function () {
    $branch = Branch::factory()->create();
    $creator = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create']);
    $approver = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.approve']);

    $overtime = OvertimeRequest::factory()->create([
        'branch_id' => $branch->id,
        'created_by' => $creator->id,
        'status' => OvertimeRequest::STATUS_PENDING_APPROVAL,
    ]);

    ApprovalRequest::factory()->create([
        'approvable_type' => OvertimeRequest::class,
        'approvable_id' => $overtime->id,
        'status' => 'in_progress',
    ]);

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/overtime-requests/{$overtime->ulid}/reject", ['reason' => 'Tidak sesuai'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_invalid_status_transition');
});

it('B2: cancel membatalkan ApprovalRequest aktif dan melewati step pending', function () {
    $branch = Branch::factory()->create();
    $actor = reviewActor(['hr_overtime', 'hr_overtime.edit'], $branch);
    Sanctum::actingAs($actor['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $branch->id,
        'status' => OvertimeRequest::STATUS_PENDING_APPROVAL,
    ]);

    $approval = ApprovalRequest::factory()->create([
        'approvable_type' => OvertimeRequest::class,
        'approvable_id' => $overtime->id,
        'status' => 'in_progress',
    ]);

    $step = ApprovalRequestStep::factory()->create([
        'approval_request_id' => $approval->id,
        'status' => 'pending',
    ]);

    postJson("/api/overtime-requests/{$overtime->ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    expect($approval->fresh()->status)->toBe('cancelled')
        ->and($approval->fresh()->completed_at)->not->toBeNull()
        ->and($step->fresh()->status)->toBe('skipped');
});

it('B2: approval yang sudah dibatalkan tidak membangkitkan kembali pengajuan (listener dilewati)', function () {
    $branch = Branch::factory()->create();
    $actor = reviewActor(['hr_overtime', 'hr_overtime.edit'], $branch);
    Sanctum::actingAs($actor['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $branch->id,
        'status' => OvertimeRequest::STATUS_PENDING_APPROVAL,
    ]);

    $approval = ApprovalRequest::factory()->create([
        'approvable_type' => OvertimeRequest::class,
        'approvable_id' => $overtime->id,
        'status' => 'in_progress',
    ]);

    postJson("/api/overtime-requests/{$overtime->ulid}/cancel")->assertOk();

    // Setelah dibatalkan, approval yang tersisa tidak boleh mengubah status menjadi approved.
    (new MirrorOvertimeApprovalStatus)->handle(
        new ApprovalRequestApproved($approval->fresh(), $actor['user']->id, true),
    );

    expect($overtime->fresh()->status)->toBe(OvertimeRequest::STATUS_CANCELLED);
});

/* -------------------------------------------------------------------------- */
/* B3 — Guard kunci payroll */
/* -------------------------------------------------------------------------- */

it('B3: update ditolak 422 hr.overtime_locked_by_payroll bila terkunci payroll', function () {
    reviewWorkdayFullTiers();
    $actor = reviewActor(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($actor['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'status' => OvertimeRequest::STATUS_DRAFT,
        'is_locked_by_payroll' => true,
    ]);

    putJson("/api/overtime-requests/{$overtime->ulid}", [
        'overtime_date' => '2026-12-07',
        'start_time' => '17:00',
        'end_time' => '18:00',
        'day_type' => 'workday',
        'reason' => 'Ubah',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_locked_by_payroll');
});

it('B3: destroy ditolak 422 hr.overtime_locked_by_payroll bila terkunci payroll', function () {
    $actor = reviewActor(['hr_overtime', 'hr_overtime.delete']);
    Sanctum::actingAs($actor['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'status' => OvertimeRequest::STATUS_DRAFT,
        'is_locked_by_payroll' => true,
    ]);

    deleteJson("/api/overtime-requests/{$overtime->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_locked_by_payroll');

    expect(OvertimeRequest::query()->whereKey($overtime->id)->exists())->toBeTrue();
});

it('B3: approve ditolak 422 hr.overtime_locked_by_payroll bila terkunci payroll', function () {
    $branch = Branch::factory()->create();
    $approver = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.approve']);

    $overtime = OvertimeRequest::factory()->create([
        'branch_id' => $branch->id,
        'status' => OvertimeRequest::STATUS_PENDING_APPROVAL,
        'is_locked_by_payroll' => true,
    ]);

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/overtime-requests/{$overtime->ulid}/approve")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_locked_by_payroll');
});

it('B3: reject ditolak 422 hr.overtime_locked_by_payroll bila terkunci payroll', function () {
    $branch = Branch::factory()->create();
    $approver = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.approve']);

    $overtime = OvertimeRequest::factory()->create([
        'branch_id' => $branch->id,
        'status' => OvertimeRequest::STATUS_PENDING_APPROVAL,
        'is_locked_by_payroll' => true,
    ]);

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/overtime-requests/{$overtime->ulid}/reject", ['reason' => 'Tolak'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_locked_by_payroll');
});

it('B3: ESS cancel ditolak 422 hr.overtime_locked_by_payroll bila terkunci payroll', function () {
    $actor = reviewActor(['ess']);
    Sanctum::actingAs($actor['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'status' => OvertimeRequest::STATUS_APPROVED,
        'is_locked_by_payroll' => true,
    ]);

    postJson("/api/ess/overtime-requests/{$overtime->ulid}/cancel")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_locked_by_payroll');
});

/* -------------------------------------------------------------------------- */
/* B4 — Cross-branch hijack & oracle, update field allowlist */
/* -------------------------------------------------------------------------- */

it('B4: store scoped menolak employee_id lintas cabang dengan 404 sebelum validasi', function () {
    reviewWorkdayFullTiers();
    $own = reviewActor(['hr_overtime', 'hr_overtime.create']);

    $otherBranch = Branch::factory()->create();
    $foreignEmployee = reviewActor(['ess'], $otherBranch)['employee'];

    Sanctum::actingAs($own['user'], ['*']);

    // Payload tidak lengkap sekalipun: 404 harus lebih dulu daripada 422.
    postJson('/api/overtime-requests', [
        'employee_id' => $foreignEmployee->id,
        'branch_id' => $own['branch']->id,
    ])->assertStatus(404);

    expect(OvertimeRequest::query()->count())->toBe(0);
});

it('B4: admin unscoped mendapat 422 bila employee_id tidak berpenempatan di branch_id', function () {
    reviewWorkdayFullTiers();

    // Admin tanpa penempatan cabang (unscoped).
    $admin = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create', 'view_all_branches']);
    Sanctum::actingAs($admin, ['*']);

    $employeeBranch = Branch::factory()->create();
    $employee = reviewActor(['ess'], $employeeBranch)['employee'];
    $otherBranch = Branch::factory()->create();

    postJson('/api/overtime-requests', [
        'employee_id' => $employee->id,
        'branch_id' => $otherBranch->id,
        'overtime_date' => '2026-12-07',
        'start_time' => '17:00',
        'end_time' => '18:00',
        'day_type' => 'workday',
        'reason' => 'Mismatch cabang',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_no_branch_assignment');

    expect(OvertimeRequest::query()->count())->toBe(0);
});

it('B4: update tidak menerima perubahan employee_id atau branch_id (allowlist jadwal)', function () {
    reviewWorkdayFullTiers();
    $actor = reviewActor(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($actor['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'status' => OvertimeRequest::STATUS_DRAFT,
    ]);

    $otherBranch = Branch::factory()->create();

    putJson("/api/overtime-requests/{$overtime->ulid}", [
        'overtime_date' => '2026-12-07',
        'start_time' => '17:00',
        'end_time' => '18:00',
        'day_type' => 'workday',
        'reason' => 'Ubah jadwal',
        'employee_id' => 999999,
        'branch_id' => $otherBranch->id,
    ])->assertOk();

    $fresh = $overtime->fresh();

    expect($fresh->employee_id)->toBe($actor['employee']->id)
        ->and($fresh->branch_id)->toBe($actor['branch']->id);
});

it('B4: scalarInt menolak notasi ilmiah 1e5 sebagai branch_id (404 bukan salah baca)', function () {
    $own = reviewActor(['hr_overtime', 'hr_overtime.create']);
    Sanctum::actingAs($own['user'], ['*']);

    // "1e5" sebelumnya diparse menjadi 100000 lewat (int) cast. Sekarang: null -> tidak cocok -> 404.
    postJson('/api/overtime-requests', ['branch_id' => '1e5'])
        ->assertStatus(404);
});

/* -------------------------------------------------------------------------- */
/* B5 — Rate config: partial PUT, rentang terbalik, date format, nonaktif */
/* -------------------------------------------------------------------------- */

it('B5: PUT parsial hanya multiplier berhasil', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($user, ['*']);

    $config = OvertimeRateConfig::factory()->create([
        'day_type' => 'holiday',
        'hour_tier_from' => 5,
        'hour_tier_to' => null,
        'multiplier' => '2.00',
        'effective_from' => '2031-01-01',
        'effective_to' => null,
    ]);

    putJson("/api/overtime-rate-configs/{$config->ulid}", ['multiplier' => '2.75'])
        ->assertOk();

    expect($config->fresh()->multiplier)->toBe('2.75');
});

it('B5: PATCH parsial is_active=false berhasil dan tidak memicu overlap', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($user, ['*']);

    $config = OvertimeRateConfig::factory()->create([
        'day_type' => 'holiday',
        'hour_tier_from' => 1,
        'hour_tier_to' => 8,
        'effective_from' => '2032-01-01',
        'effective_to' => '2032-12-31',
    ]);

    patchJson("/api/overtime-rate-configs/{$config->ulid}", ['is_active' => false])
        ->assertOk();

    expect($config->fresh()->is_active)->toBeFalse();
});

it('B5: tier terbalik (to < from) ditolak 422 bila dikirim lewat PUT dengan nilai tersimpan', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($user, ['*']);

    $config = OvertimeRateConfig::factory()->create([
        'day_type' => 'workday',
        'hour_tier_from' => 2,
        'hour_tier_to' => null,
        'effective_from' => '2033-01-01',
    ]);

    // Hanya hour_tier_to dikirim; tier_from tersimpan = 2 -> to=1 terbalik.
    putJson("/api/overtime-rate-configs/{$config->ulid}", ['hour_tier_to' => 1])
        ->assertStatus(422);
});

it('B5: effective_to < effective_from ditolak 422 (rentang tanggal terbalik)', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/overtime-rate-configs', [
        'day_type' => 'workday',
        'hour_tier_from' => 1,
        'hour_tier_to' => 1,
        'multiplier' => '1.50',
        'effective_from' => '2034-06-01',
        'effective_to' => '2034-01-01',
    ])->assertStatus(422);
});

it('B5: effective_from wajib format Y-m-d (menolak 01/06/2034)', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/overtime-rate-configs', [
        'day_type' => 'workday',
        'hour_tier_from' => 1,
        'multiplier' => '1.50',
        'effective_from' => '01/06/2034',
    ])->assertStatus(422);
});

/* -------------------------------------------------------------------------- */
/* B6 — ESS menyimpan company_id dari penempatan */
/* -------------------------------------------------------------------------- */

it('B6: ESS store menyimpan company_id dari penempatan karyawan (tanpa default diam-diam)', function () {
    reviewWorkdayFullTiers();

    $company = Company::factory()->create();
    $branch = Branch::factory()->create();
    $user = createTestUserWithPermissions(['ess']);
    $employee = $user->employee;

    Employment::factory()
        ->withBranch($branch->id)
        ->create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'is_current' => true,
        ]);

    Sanctum::actingAs($user, ['*']);

    $response = postJson('/api/ess/overtime-requests', [
        'overtime_date' => '2026-12-07',
        'start_time' => '17:00',
        'end_time' => '18:00',
        'day_type' => 'workday',
        'reason' => 'Penyelesaian laporan',
    ])->assertStatus(201);

    expect(OvertimeRequest::query()->whereKey($response->json('data.id'))->value('company_id'))
        ->toBe($company->id);
});

/* -------------------------------------------------------------------------- */
/* B7 — Reject: validasi reason max:1000 dan kode error */
/* -------------------------------------------------------------------------- */

it('B7: reject menolak alasan lebih dari 1000 karakter dengan 422', function () {
    $branch = Branch::factory()->create();
    $approver = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.approve']);

    $overtime = OvertimeRequest::factory()->create([
        'branch_id' => $branch->id,
        'status' => OvertimeRequest::STATUS_PENDING_APPROVAL,
    ]);

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/overtime-requests/{$overtime->ulid}/reject", ['reason' => str_repeat('a', 1001)])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);

    expect($overtime->fresh()->status)->toBe(OvertimeRequest::STATUS_PENDING_APPROVAL);
});

it('B7: reject tanpa alasan menghasilkan 422 validasi (bukan status transition)', function () {
    $branch = Branch::factory()->create();
    $approver = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.approve']);

    $overtime = OvertimeRequest::factory()->create([
        'branch_id' => $branch->id,
        'status' => OvertimeRequest::STATUS_PENDING_APPROVAL,
    ]);

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/overtime-requests/{$overtime->ulid}/reject", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);
});

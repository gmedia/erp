<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\OvertimeRateConfig;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Services\Hr\OvertimeMultiplierCalculator;
use Carbon\CarbonImmutable;
use Database\Seeders\OvertimeRateConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('hr');

/**
 * Tarif PP 35/2021 mandiri per test (tidak bergantung pada seeder atau test lain).
 */
function seedOvertimeRates(): void
{
    $rows = [
        ['workday', 1, 1, '1.50'],
        ['workday', 2, null, '2.00'],
        ['weekend_5day', 1, 8, '2.00'],
        ['weekend_5day', 9, 9, '3.00'],
        ['weekend_5day', 10, null, '4.00'],
        ['weekend_6day', 1, 7, '2.00'],
        ['weekend_6day', 8, 8, '3.00'],
        ['weekend_6day', 9, null, '4.00'],
        ['holiday', 1, 8, '2.00'],
        ['holiday', 9, 9, '3.00'],
        ['holiday', 10, null, '4.00'],
    ];

    foreach ($rows as [$dayType, $from, $to, $multiplier]) {
        OvertimeRateConfig::factory()->create([
            'day_type' => $dayType,
            'hour_tier_from' => $from,
            'hour_tier_to' => $to,
            'multiplier' => $multiplier,
            'effective_from' => '2024-01-01',
        ]);
    }
}

/**
 * Karyawan dengan cabang, plus user login. Izin diberikan per test.
 *
 * @param  list<string>  $permissions
 * @return array{user: User, employee: Employee, branch: Branch}
 */
function overtimeActor(array $permissions, ?Branch $branch = null): array
{
    $branch ??= Branch::factory()->create();
    $user = createTestUserWithPermissions($permissions);
    $employee = $user->employee;

    Employment::factory()
        ->withBranch($branch->id)
        ->create([
            'employee_id' => $employee->id,
            'is_current' => true,
        ]);

    return ['user' => $user, 'employee' => $employee->fresh(), 'branch' => $branch];
}

/**
 * Payload pengajuan lembur valid untuk tanggal tertentu.
 *
 * @return array<string, mixed>
 */
function overtimePayload(array $overrides = []): array
{
    return array_merge([
        'employee_id' => null,
        'branch_id' => null,
        'overtime_date' => '2026-12-07',
        'start_time' => '17:00',
        'end_time' => '20:00',
        'is_overnight' => false,
        'day_type' => 'workday',
        'reason' => 'Penyelesaian laporan bulanan',
    ], $overrides);
}

function calculatorFor(string $date, string $start, string $end, bool $overnight, string $dayType): array
{
    return app(OvertimeMultiplierCalculator::class)->calculate(
        CarbonImmutable::parse($date),
        $start,
        $end,
        $overnight,
        $dayType,
    );
}

/* -------------------------------------------------------------------------- */
/* Kalkulasi PP 35/2021 */
/* -------------------------------------------------------------------------- */

it('menghitung workday 3 jam sebagai 1x1.50 + 2x2.00 = 5.50', function () {
    seedOvertimeRates();

    $result = calculatorFor('2026-12-07', '17:00', '20:00', false, 'workday');

    expect($result['duration_minutes'])->toBe(180)
        ->and($result['multiplier_hours'])->toBe('5.50')
        ->and($result['hourly_divisor'])->toBe(173);
});

it('menghitung weekend_5day 10 jam sebagai 8x2 + 1x3 + 1x4 = 23.00', function () {
    seedOvertimeRates();

    $result = calculatorFor('2026-12-05', '08:00', '18:00', false, 'weekend_5day');

    expect($result['duration_minutes'])->toBe(600)
        ->and($result['multiplier_hours'])->toBe('23.00');
});

it('menghitung weekend_6day dengan tier 7 jam, tier 8 jam, dan sisanya', function () {
    seedOvertimeRates();

    // 9 jam: 7x2 + 1x3 + 1x4 = 21.00
    $result = calculatorFor('2026-12-05', '08:00', '17:00', false, 'weekend_6day');

    expect($result['multiplier_hours'])->toBe('21.00');
});

it('menghitung lembur lewat tengah malam (22:00-02:00) sebagai 4 jam workday', function () {
    seedOvertimeRates();

    // 4 jam: 1x1.50 + 3x2.00 = 7.50
    $result = calculatorFor('2026-12-07', '22:00', '02:00', true, 'workday');

    expect($result['duration_minutes'])->toBe(240)
        ->and($result['multiplier_hours'])->toBe('7.50');
});

it('menghitung pecahan menit 90 menit sebagai 1x1.50 + 0.5x2.00 = 2.50', function () {
    seedOvertimeRates();

    $result = calculatorFor('2026-12-07', '17:00', '18:30', false, 'workday');

    expect($result['duration_minutes'])->toBe(90)
        ->and($result['multiplier_hours'])->toBe('2.50');
});

it('menolak 422 bila tidak ada konfigurasi tarif untuk tanggal tersebut', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/overtime-requests', overtimePayload([
        'employee_id' => $user->employee->id,
        'branch_id' => Branch::factory()->create()->id,
    ]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_rate_not_configured');

    expect(OvertimeRequest::query()->count())->toBe(0);
});

it('seeder tarif PP 35/2021 idempoten dan menghasilkan 11 lapisan resmi', function () {
    $this->seed(OvertimeRateConfigSeeder::class);
    $this->seed(OvertimeRateConfigSeeder::class);

    expect(OvertimeRateConfig::query()->count())->toBe(11)
        ->and(OvertimeRateConfig::query()->where('day_type', 'workday')->count())->toBe(2)
        ->and(OvertimeRateConfig::query()->where('hourly_divisor', '!=', 173)->exists())->toBeFalse();
});

it('menolak durasi nol atau lebih dari 12 jam dengan 422', function () {
    seedOvertimeRates();

    expect(fn () => calculatorFor('2026-12-07', '17:00', '17:00', false, 'workday'))
        ->toThrow(ApiErrorException::class);

    expect(fn () => calculatorFor('2026-12-07', '06:00', '19:00', false, 'workday'))
        ->toThrow(ApiErrorException::class);
});

/* -------------------------------------------------------------------------- */
/* Validasi tarif: overlap 2D, partial PUT, non-scalar */
/* -------------------------------------------------------------------------- */

it('menolak tier yang overlap pada tipe hari dan rentang tanggal yang sama', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create']);
    Sanctum::actingAs($user, ['*']);

    OvertimeRateConfig::factory()->create([
        'day_type' => 'holiday',
        'hour_tier_from' => 1,
        'hour_tier_to' => 8,
        'multiplier' => '2.00',
        'effective_from' => '2026-01-01',
        'effective_to' => '2026-12-31',
    ]);

    postJson('/api/overtime-rate-configs', [
        'day_type' => 'holiday',
        'hour_tier_from' => 5,
        'hour_tier_to' => 9,
        'multiplier' => '3.00',
        'effective_from' => '2026-06-01',
        'effective_to' => '2026-07-31',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_rate_overlap');
});

it('mengizinkan tier yang sama bila rentang tanggal tidak bertabrakan', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create']);
    Sanctum::actingAs($user, ['*']);

    OvertimeRateConfig::factory()->create([
        'day_type' => 'holiday',
        'hour_tier_from' => 1,
        'hour_tier_to' => 8,
        'effective_from' => '2025-01-01',
        'effective_to' => '2025-12-31',
    ]);

    postJson('/api/overtime-rate-configs', [
        'day_type' => 'holiday',
        'hour_tier_from' => 1,
        'hour_tier_to' => 8,
        'multiplier' => '2.00',
        'effective_from' => '2026-01-01',
    ])->assertStatus(201);
});

it('PUT parsial mempertahankan nilai lama untuk field yang tidak dikirim', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($user, ['*']);

    $config = OvertimeRateConfig::factory()->create([
        'day_type' => 'workday',
        'hour_tier_from' => 3,
        'hour_tier_to' => null,
        'multiplier' => '2.50',
        'effective_from' => '2030-01-01',
    ]);

    \Pest\Laravel\putJson("/api/overtime-rate-configs/{$config->ulid}", [
        'day_type' => 'workday',
        'hour_tier_from' => 3,
        'effective_from' => '2030-01-01',
        'multiplier' => '2.75',
    ])->assertOk();

    $config->refresh();

    expect($config->multiplier)->toBe('2.75')
        ->and($config->hourly_divisor)->toBe(173)
        ->and($config->is_active)->toBeTrue();
});

it('menolak input array atau non-scalar pada pengajuan dengan 422 bukan 500', function () {
    $user = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/overtime-requests', [
        'employee_id' => ['x'],
        'branch_id' => ['y'],
        'overtime_date' => ['2026-12-07'],
        'start_time' => ['17:00'],
        'end_time' => ['20:00'],
        'day_type' => ['workday'],
        'reason' => ['x'],
    ])->assertStatus(422);
});

/* -------------------------------------------------------------------------- */
/* Siklus penuh, SoD, kunci payroll, isolasi cabang */
/* -------------------------------------------------------------------------- */

it('menjalankan siklus draft -> submit -> approve', function () {
    seedOvertimeRates();
    $actor = overtimeActor(['hr_overtime', 'hr_overtime.create', 'hr_overtime.edit', 'hr_overtime.approve']);
    $approver = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.approve']);
    Sanctum::actingAs($actor['user'], ['*']);

    $created = postJson('/api/overtime-requests', overtimePayload([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
    ]))->assertStatus(201)->json('data');

    expect($created['status'])->toBe('draft')
        ->and($created['multiplier_hours'])->toBe('5.50');

    postJson("/api/overtime-requests/{$created['ulid']}/submit")
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_approval');

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/overtime-requests/{$created['ulid']}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');
});

it('menjalankan siklus draft -> submit -> reject dengan alasan', function () {
    seedOvertimeRates();
    $actor = overtimeActor(['hr_overtime', 'hr_overtime.create']);
    $approver = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.approve']);

    Sanctum::actingAs($actor['user'], ['*']);
    $created = postJson('/api/overtime-requests', overtimePayload([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
    ]))->assertStatus(201)->json('data');

    postJson("/api/overtime-requests/{$created['ulid']}/submit")->assertOk();

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/overtime-requests/{$created['ulid']}/reject", ['reason' => 'Tidak ada persetujuan atasan'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.rejection_reason', 'Tidak ada persetujuan atasan');
});

it('menolak self-approval 403 bila approver adalah pembuat dokumen', function () {
    seedOvertimeRates();
    $actor = overtimeActor(['hr_overtime', 'hr_overtime.create', 'hr_overtime.approve']);
    Sanctum::actingAs($actor['user'], ['*']);

    $created = postJson('/api/overtime-requests', overtimePayload([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
    ]))->assertStatus(201)->json('data');

    postJson("/api/overtime-requests/{$created['ulid']}/submit")->assertOk();

    postJson("/api/overtime-requests/{$created['ulid']}/approve")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'hr.overtime_self_approval_forbidden');
});

it('menolak self-approval 403 bila approver adalah karyawan yang diajukan', function () {
    seedOvertimeRates();
    $actor = overtimeActor(['hr_overtime', 'hr_overtime.approve']);
    $creator = createTestUserWithPermissions(['hr_overtime', 'hr_overtime.create']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'created_by' => $creator->id,
        'status' => OvertimeRequest::STATUS_PENDING_APPROVAL,
    ]);

    Sanctum::actingAs($actor['user'], ['*']);

    postJson("/api/overtime-requests/{$overtime->ulid}/approve")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'hr.overtime_self_approval_forbidden');
});

it('menolak cancel 422 bila sudah dikunci payroll', function () {
    $actor = overtimeActor(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($actor['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'status' => OvertimeRequest::STATUS_APPROVED,
        'is_locked_by_payroll' => true,
    ]);

    postJson("/api/overtime-requests/{$overtime->ulid}/cancel")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.overtime_locked_by_payroll');
});

it('mengizinkan cancel bila belum dikunci payroll', function () {
    $actor = overtimeActor(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($actor['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'status' => OvertimeRequest::STATUS_DRAFT,
    ]);

    postJson("/api/overtime-requests/{$overtime->ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

it('mengembalikan 404 lintas cabang sebelum validasi berjalan', function () {
    $own = overtimeActor(['hr_overtime', 'hr_overtime.create']);
    $otherBranch = Branch::factory()->create();

    Sanctum::actingAs($own['user'], ['*']);

    // Payload kosong sekalipun: 404 harus lebih dulu daripada 422 validasi.
    postJson('/api/overtime-requests', ['branch_id' => $otherBranch->id])
        ->assertStatus(404);
});

it('menolak akses detail pengajuan di cabang lain dengan 404', function () {
    $own = overtimeActor(['hr_overtime', 'hr_overtime.edit']);
    $otherBranch = Branch::factory()->create();

    $foreign = OvertimeRequest::factory()->create(['branch_id' => $otherBranch->id]);

    Sanctum::actingAs($own['user'], ['*']);

    getJson("/api/overtime-requests/{$foreign->ulid}")->assertStatus(404);
});

it('tetap 404 bila memakai id numerik dari pengajuan cabang lain (tidak ada kebocoran lewat id)', function () {
    $own = overtimeActor(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($own['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'branch_id' => Branch::factory()->create()->id,
    ]);

    getJson("/api/overtime-requests/{$overtime->id}")->assertStatus(404);
});

it('mencatat registri approval history untuk overtime_request', function () {
    $actor = overtimeActor(['hr_overtime', 'hr_overtime.edit']);
    Sanctum::actingAs($actor['user'], ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
    ]);

    getJson("/api/entity-states/overtime_request/{$overtime->ulid}/approvals")
        ->assertOk()
        ->assertJsonStructure(['data']);
});

/* -------------------------------------------------------------------------- */
/* ESS self-service & imunitas IDOR */
/* -------------------------------------------------------------------------- */

it('ESS membuat pengajuan untuk karyawan sendiri dan mengabaikan employee_id dari klien', function () {
    seedOvertimeRates();
    $actor = overtimeActor(['ess']);
    $other = overtimeActor(['ess']);
    Sanctum::actingAs($actor['user'], ['*']);

    $response = postJson('/api/ess/overtime-requests', overtimePayload([
        'employee_id' => $other['employee']->id,
    ]))->assertStatus(201);

    $overtime = OvertimeRequest::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

    expect($overtime->employee_id)->toBe($actor['employee']->id)
        ->and($overtime->branch_id)->toBe($actor['branch']->id);
});

it('ESS mengembalikan 404 untuk pengajuan milik karyawan lain (IDOR)', function () {
    $owner = overtimeActor(['ess']);
    $attacker = overtimeActor(['ess']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $owner['employee']->id,
        'branch_id' => $owner['branch']->id,
        'status' => OvertimeRequest::STATUS_DRAFT,
    ]);

    Sanctum::actingAs($attacker['user'], ['*']);

    postJson("/api/ess/overtime-requests/{$overtime->ulid}/submit")->assertStatus(404);
    postJson("/api/ess/overtime-requests/{$overtime->ulid}/cancel")->assertStatus(404);

    expect($overtime->fresh()->status)->toBe(OvertimeRequest::STATUS_DRAFT);
});

it('ESS index hanya menampilkan pengajuan milik sendiri', function () {
    $me = overtimeActor(['ess']);
    $other = overtimeActor(['ess']);

    OvertimeRequest::factory()->create([
        'employee_id' => $me['employee']->id,
        'branch_id' => $me['branch']->id,
    ]);
    OvertimeRequest::factory()->create([
        'employee_id' => $other['employee']->id,
        'branch_id' => $other['branch']->id,
    ]);

    Sanctum::actingAs($me['user'], ['*']);

    $items = getJson('/api/ess/overtime-requests')->assertOk()->json('data');

    expect($items)->toHaveCount(1)
        ->and($items[0]['employee_id'])->toBe($me['employee']->id);
});

it('ESS menolak akses tanpa izin ess dengan 403', function () {
    $user = createTestUserWithPermissions([]);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/ess/overtime-requests')->assertStatus(403);
});

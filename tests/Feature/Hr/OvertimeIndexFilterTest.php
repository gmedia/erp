<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\OvertimeRateConfig;
use App\Models\OvertimeRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('hr');

/**
 * Regresi blocker B4 review PR #1056: index() lembur wajib menghormati
 * search, start_date/end_date, dan per_page; show() memuat relasi.
 */
function overtimeIndexRequest(Branch $branch, string $name, array $attributes = []): OvertimeRequest
{
    return OvertimeRequest::factory()->create(array_merge([
        'employee_id' => Employee::factory()->create(['name' => $name])->id,
        'branch_id' => $branch->id,
    ], $attributes));
}

it('B4: index memfilter search berdasarkan nomor pengajuan, alasan, dan nama karyawan', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['hr_overtime', 'view_all_branches']), ['*']);
    $branch = Branch::factory()->create();

    overtimeIndexRequest($branch, 'Andini Pratama', ['request_number' => 'HR-OT-90000001', 'reason' => 'Audit gudang']);
    overtimeIndexRequest($branch, 'Budi Santoso', ['request_number' => 'HR-OT-90000002', 'reason' => 'Rekonsiliasi bank']);

    $byNumber = getJson('/api/overtime-requests?search=90000001')->assertOk()->json('data');
    $byReason = getJson('/api/overtime-requests?search=Rekonsiliasi')->assertOk()->json('data');
    $byEmployee = getJson('/api/overtime-requests?search=Andini')->assertOk()->json('data');

    expect($byNumber)->toHaveCount(1)
        ->and($byNumber[0]['request_number'])->toBe('HR-OT-90000001')
        ->and($byReason)->toHaveCount(1)
        ->and($byReason[0]['request_number'])->toBe('HR-OT-90000002')
        ->and($byEmployee)->toHaveCount(1)
        ->and($byEmployee[0]['request_number'])->toBe('HR-OT-90000001');
});

it('B4: index memfilter start_date dan end_date inklusif serta mengabaikan tanggal tidak valid', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['hr_overtime', 'view_all_branches']), ['*']);
    $branch = Branch::factory()->create();

    overtimeIndexRequest($branch, 'Citra Lestari', ['overtime_date' => '2031-03-01']);
    overtimeIndexRequest($branch, 'Dewi Anggraini', ['overtime_date' => '2031-03-10']);
    overtimeIndexRequest($branch, 'Eko Wibowo', ['overtime_date' => '2031-03-20']);

    $range = getJson('/api/overtime-requests?start_date=2031-03-05&end_date=2031-03-15')
        ->assertOk()
        ->json('data');
    $from = getJson('/api/overtime-requests?start_date=2031-03-10')->assertOk()->json('data');
    $to = getJson('/api/overtime-requests?end_date=2031-03-10')->assertOk()->json('data');
    $invalid = getJson('/api/overtime-requests?start_date=2031-02-31&end_date[]=x')->assertOk()->json('data');

    expect($range)->toHaveCount(1)
        ->and($range[0]['overtime_date'])->toStartWith('2031-03-10')
        ->and($from)->toHaveCount(2)
        ->and($to)->toHaveCount(2)
        ->and($invalid)->toHaveCount(3);
});

it('B4: index menghormati per_page dan membatasinya 1..100', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['hr_overtime', 'view_all_branches']), ['*']);
    $branch = Branch::factory()->create();
    $employee = Employee::factory()->create();

    OvertimeRequest::factory()->count(3)->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
    ]);

    $two = getJson('/api/overtime-requests?per_page=2')->assertOk();
    $zero = getJson('/api/overtime-requests?per_page=0')->assertOk();
    $huge = getJson('/api/overtime-requests?per_page=100000')->assertOk();
    $array = getJson('/api/overtime-requests?per_page[]=1')->assertOk();

    expect($two->json('per_page'))->toBe(2)
        ->and($two->json('data'))->toHaveCount(2)
        ->and($zero->json('per_page'))->toBe(1)
        ->and($huge->json('per_page'))->toBe(100)
        ->and($array->json('per_page'))->toBe(15);
});

it('B4: show memuat relasi employee dan branch', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['hr_overtime', 'view_all_branches']), ['*']);
    $branch = Branch::factory()->create(['name' => 'Cabang Show Lembur']);
    $overtime = overtimeIndexRequest($branch, 'Fajar Nugroho');

    getJson("/api/overtime-requests/{$overtime->ulid}")
        ->assertOk()
        ->assertJsonPath('data.employee.name', 'Fajar Nugroho')
        ->assertJsonPath('data.branch.name', 'Cabang Show Lembur');
});

it('B4: rate config index menerapkan search dan per_page pada paginasi nyata', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['hr_overtime']), ['*']);

    OvertimeRateConfig::factory()->create(['day_type' => 'workday', 'hour_tier_from' => 1, 'hour_tier_to' => 1, 'effective_from' => '2050-01-01']);
    OvertimeRateConfig::factory()->create(['day_type' => 'workday', 'hour_tier_from' => 2, 'hour_tier_to' => null, 'effective_from' => '2050-01-01']);
    OvertimeRateConfig::factory()->create(['day_type' => 'holiday', 'hour_tier_from' => 1, 'hour_tier_to' => 8, 'effective_from' => '2050-01-01']);

    $paged = getJson('/api/overtime-rate-configs?per_page=2')->assertOk();
    $byDayType = getJson('/api/overtime-rate-configs?search=holiday')->assertOk()->json('data');
    $byTier = getJson('/api/overtime-rate-configs?search=8')->assertOk()->json('data');
    $clamped = getJson('/api/overtime-rate-configs?per_page=0')->assertOk();

    expect($paged->json('per_page'))->toBe(2)
        ->and($paged->json('total'))->toBe(3)
        ->and($paged->json('data'))->toHaveCount(2)
        ->and($byDayType)->toHaveCount(1)
        ->and($byDayType[0]['day_type'])->toBe('holiday')
        ->and($byTier)->toHaveCount(1)
        ->and($byTier[0]['hour_tier_to'])->toBe(8)
        ->and($clamped->json('per_page'))->toBe(1);
});

<?php

use App\Models\Branch;
use App\Models\Employment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/PayrollRunFixtures.php';

uses(RefreshDatabase::class)->group('hr');

const THR_HOLIDAY = '2026-03-20';

beforeEach(function () {
    payrollRunSeedReferenceData();
    Sanctum::actingAs(payrollRunActor(['hr_payroll', 'hr_payroll.create', 'hr_payroll.calculate']), ['*']);
});

/**
 * Item run THR Maret 2026 untuk satu karyawan bergaji 6.000.000.
 *
 * @param  array<string, mixed>  $employment
 * @param  list<array<string, mixed>>  $previousPlacements
 */
function thrItem(array $employment, ?string $holiday = THR_HOLIDAY, array $previousPlacements = []): PayrollItem
{
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '6000000', [], $employment)['employee'];
    payrollRunSalary($employee, 'THR', '6000000');

    foreach ($previousPlacements as $placement) {
        Employment::factory()->withBranch($branch->id)->create([
            'employee_id' => $employee->id,
            'is_current' => false,
            ...$placement,
        ]);
    }

    $run = payrollRunDraft($branch, 3, ['run_type' => PayrollRun::TYPE_THR, 'holiday_date' => $holiday]);
    postJson("/api/payroll-runs/{$run->ulid}/calculate")->assertOk();

    return PayrollItem::query()->with('lines')->where('payroll_run_id', $run->id)->firstOrFail();
}

it('membayar THR menurut masa kerja sampai hari raya', function (string $hireDate, string $expected, int $months) {
    $item = thrItem(['hire_date' => $hireDate]);

    expect($item->thr_bonus_amount)->toBe($expected)
        ->and($item->lines->firstWhere('code', 'THR')->name)->toEndWith("(masa kerja {$months}/12 bulan)");
})->with([
    'tepat 12 bulan' => ['2025-03-20', '6000000.00', 12],
    'lebih dari setahun' => ['2020-01-01', '6000000.00', 12],
    'kurang sehari dari 12 bulan' => ['2025-03-21', '5500000.00', 11],
    '7 bulan' => ['2025-08-20', '3500000.00', 7],
    'tepat 1 bulan' => ['2026-02-20', '500000.00', 1],
    'kurang dari 1 bulan' => ['2026-02-21', '0.00', 0],
    'masuk setelah hari raya' => ['2026-03-25', '0.00', 0],
]);

it('tanpa tanggal hari raya membayar komponen THR apa adanya', function () {
    $item = thrItem(['hire_date' => '2026-02-01'], holiday: null);

    expect($item->thr_bonus_amount)->toBe('6000000.00')
        ->and($item->lines->firstWhere('code', 'THR')->name)->toBe('Tunjangan Hari Raya');
});

it('menggabungkan penempatan yang bersambung dan memulai ulang setelah jeda kerja', function (string $previousEnd, string $expected) {
    $item = thrItem(['hire_date' => '2025-12-20'], previousPlacements: [
        ['hire_date' => '2024-01-01', 'termination_date' => $previousEnd],
    ]);

    expect($item->thr_bonus_amount)->toBe($expected);
})->with([
    'kontrak diperpanjang tanpa jeda' => ['2025-12-19', '6000000.00'],
    'jeda dua bulan' => ['2025-10-20', '1500000.00'],
]);

it('menerapkan aturan 30 hari untuk hubungan kerja yang berakhir sebelum hari raya', function (array $employment, string $expected) {
    $item = thrItem(['hire_date' => '2020-01-01', ...$employment]);

    expect($item->thr_bonus_amount)->toBe($expected);
})->with([
    'tetap, berakhir 10 hari sebelumnya' => [['termination_date' => '2026-03-10', 'employment_type' => 'permanent'], '6000000.00'],
    'jenis tidak tercatat' => [['termination_date' => '2026-03-10', 'employment_type' => null], '6000000.00'],
    'kontrak berakhir sebelum hari raya' => [['termination_date' => '2026-03-10', 'employment_type' => 'contract'], '0.00'],
    'kontrak berakhir setelah hari raya' => [['termination_date' => '2026-03-31', 'employment_type' => 'contract'], '6000000.00'],
]);

it('tidak membayar karyawan yang berhenti lebih dari 30 hari sebelum hari raya', function () {
    $item = thrItem(
        ['hire_date' => '2020-01-01', 'termination_date' => '2026-03-02', 'employment_type' => 'permanent'],
        holiday: '2026-04-10',
    );

    expect($item->thr_bonus_amount)->toBe('0.00');
});

it('menyimpan tanggal hari raya hanya untuk run THR di sekitar periodenya', function () {
    $payload = ['branch_id' => Branch::factory()->create()->id, 'period_year' => 2026, 'period_month' => 3];

    postJson('/api/payroll-runs', [...$payload, 'run_type' => 'thr', 'holiday_date' => THR_HOLIDAY])
        ->assertCreated()
        ->assertJsonPath('data.holiday_date', THR_HOLIDAY);

    foreach ([
        ['run_type' => 'regular', 'holiday_date' => THR_HOLIDAY],
        ['run_type' => 'thr', 'holiday_date' => '2026-02-28'],
        ['run_type' => 'thr', 'holiday_date' => '2026-05-01'],
        ['run_type' => 'thr', 'holiday_date' => '20-03-2026'],
        ['run_type' => 'thr', 'holiday_date' => ['2026-03-20']],
    ] as $invalid) {
        postJson('/api/payroll-runs', [...$payload, ...$invalid])
            ->assertStatus(422)
            ->assertJsonValidationErrors('holiday_date');
    }

    postJson('/api/payroll-runs', [...$payload, 'run_type' => 'regular', 'holiday_date' => ''])
        ->assertCreated()
        ->assertJsonPath('data.holiday_date', null);
});

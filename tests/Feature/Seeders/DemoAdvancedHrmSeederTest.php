<?php

use App\Models\AppraisalCycle;
use App\Models\BiometricAttendanceLog;
use App\Models\BiometricDevice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use App\Models\Employment;
use App\Models\JobApplicant;
use App\Models\JobOffer;
use App\Models\JobVacancy;
use App\Models\KpiIndicator;
use App\Models\OvertimeRule;
use App\Models\ShiftPattern;
use App\Models\ShiftRotation;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use Database\Seeders\DemoAdvancedHrmSeeder;
use Database\Seeders\WorkShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('hr');

function advancedHrmDemoSetup(): void
{
    seed(WorkShiftSeeder::class);

    $company = Company::factory()->create([
        'name' => 'PT Sinar Nusantara',
        'is_default' => true,
    ]);
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'name' => 'Kantor Pusat',
    ]);
    Branch::factory()->create([
        'company_id' => $company->id,
        'name' => 'Jakarta Selatan',
    ]);

    User::factory()->create([
        'name' => 'Admin User',
        'email' => config('app.admin'),
    ]);

    foreach (range(1, 9) as $index) {
        $user = in_array($index, [3, 4], true)
            ? User::factory()->create([
                'name' => 'Karyawan ' . $index,
                'email' => 'karyawan.' . $index . '@example.com',
            ])
            : null;

        $employee = Employee::factory()->create([
            'user_id' => $user?->id,
            'employee_id' => sprintf('EMP-%06d', $index),
            'name' => 'Karyawan ' . $index,
            'email' => 'karyawan.' . $index . '@example.com',
        ]);

        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'is_current' => true,
        ]);
    }
}

/**
 * @return array<string, int>
 */
function advancedHrmDemoCounts(): array
{
    return [
        'vacancies' => JobVacancy::query()->count(),
        'applicants' => JobApplicant::query()->count(),
        'offers' => JobOffer::query()->count(),
        'cycles' => AppraisalCycle::query()->count(),
        'appraisals' => EmployeeAppraisal::query()->count(),
        'kpis' => KpiIndicator::query()->count(),
        'patterns' => ShiftPattern::query()->count(),
        'rotations' => ShiftRotation::query()->count(),
        'swaps' => ShiftSwapRequest::query()->count(),
        'overtime_rules' => OvertimeRule::query()->count(),
        'devices' => BiometricDevice::query()->count(),
        'logs' => BiometricAttendanceLog::query()->count(),
    ];
}

it('mengisi seluruh tahap rekrutmen, penilaian, shift, dan biometrik secara idempoten', function () {
    advancedHrmDemoSetup();

    $this->seed(DemoAdvancedHrmSeeder::class);

    $counts = advancedHrmDemoCounts();

    expect($counts)->toBe([
        'vacancies' => 6,
        'applicants' => 10,
        'offers' => 5,
        'cycles' => 3,
        'appraisals' => 8,
        'kpis' => 7,
        'patterns' => 4,
        'rotations' => 7,
        'swaps' => 4,
        'overtime_rules' => 2,
        'devices' => 3,
        'logs' => 13,
    ]);

    expect(JobVacancy::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe(collect(JobVacancy::STATUSES)->sort()->values()->all())
        ->and(JobApplicant::query()->pluck('stage')->unique()->sort()->values()->all())
        ->toBe(collect(JobApplicant::STAGES)->sort()->values()->all())
        ->and(JobOffer::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe(collect(JobOffer::STATUSES)->sort()->values()->all())
        ->and(AppraisalCycle::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe([AppraisalCycle::STATUS_ACTIVE, AppraisalCycle::STATUS_CLOSED, AppraisalCycle::STATUS_DRAFT])
        ->and(EmployeeAppraisal::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe([
            EmployeeAppraisal::STATUS_CALIBRATED,
            EmployeeAppraisal::STATUS_DRAFT,
            EmployeeAppraisal::STATUS_FINALIZED,
            EmployeeAppraisal::STATUS_SUBMITTED,
        ])
        ->and(ShiftPattern::query()->where('is_active', true)->exists())->toBeTrue()
        ->and(ShiftPattern::query()->where('is_active', false)->exists())->toBeTrue()
        ->and(ShiftRotation::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe([ShiftRotation::STATUS_ACTIVE, ShiftRotation::STATUS_ENDED])
        ->and(ShiftSwapRequest::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe([
            ShiftSwapRequest::STATUS_APPROVED,
            ShiftSwapRequest::STATUS_CANCELLED,
            ShiftSwapRequest::STATUS_PENDING,
            ShiftSwapRequest::STATUS_REJECTED,
        ])
        ->and(BiometricDevice::query()->where('is_active', true)->exists())->toBeTrue()
        ->and(BiometricDevice::query()->where('is_active', false)->exists())->toBeTrue()
        ->and(BiometricAttendanceLog::query()->pluck('direction')->unique()->sort()->values()->all())
        ->toBe([
            BiometricAttendanceLog::DIRECTION_IN,
            BiometricAttendanceLog::DIRECTION_OUT,
            BiometricAttendanceLog::DIRECTION_UNKNOWN,
        ])
        ->and(BiometricAttendanceLog::query()
            ->where('error_code', BiometricAttendanceLog::ERROR_EMPLOYEE_NOT_FOUND)
            ->exists())->toBeTrue();

    $visibleTexts = collect()
        ->merge(JobVacancy::query()->pluck('title'))
        ->merge(JobVacancy::query()->pluck('description')->filter())
        ->merge(JobApplicant::query()->pluck('name'))
        ->merge(JobApplicant::query()->pluck('email'))
        ->merge(AppraisalCycle::query()->pluck('name'))
        ->merge(KpiIndicator::query()->pluck('name'))
        ->merge(ShiftPattern::query()->pluck('name'))
        ->merge(ShiftSwapRequest::query()->pluck('reason'))
        ->merge(BiometricDevice::query()->pluck('name'))
        ->implode(' | ');

    foreach (['sample', 'dummy', 'test', 'contoh', 'lorem', 'gmedia'] as $word) {
        expect(mb_strtolower($visibleTexts))->not->toContain($word);
    }

    $this->seed(DemoAdvancedHrmSeeder::class);

    expect(advancedHrmDemoCounts())->toBe($counts);
});

it('tidak gagal saat prasyarat data demo belum tersedia', function () {
    $this->seed(DemoAdvancedHrmSeeder::class);

    expect(advancedHrmDemoCounts())->toBe([
        'vacancies' => 0,
        'applicants' => 0,
        'offers' => 0,
        'cycles' => 0,
        'appraisals' => 0,
        'kpis' => 0,
        'patterns' => 0,
        'rotations' => 0,
        'swaps' => 0,
        'overtime_rules' => 0,
        'devices' => 0,
        'logs' => 0,
    ]);
});

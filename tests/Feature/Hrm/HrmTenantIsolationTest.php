<?php

use App\Models\AppraisalCycle;
use App\Models\AttendanceRecord;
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
use App\Models\Permission;
use App\Models\ShiftPattern;
use App\Models\ShiftRotation;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\Biometric\BiometricDeviceToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Isolasi lintas perusahaan untuk modul HRM talent (T6D-PR8, #1398).
 *
 * Kontrak yang dikunci (anti-IDOR, anti-oracle keberadaan data):
 * - ULID milik perusahaan lain di URL -> 404 seragam (recruitment, shift, biometrik) atau 403
 *   `company.scope_forbidden` (performa; kontrak ini sudah dikunci di PerformanceAppraisalCoverageTest).
 *   Tidak pernah 200 dan tidak membocorkan field.
 * - ID/ULID milik perusahaan lain di payload -> 422 (atau 403 untuk payload write yang dicek lebih dulu),
 *   bukan 201/200.
 * - Filter daftar milik perusahaan lain -> 200 dengan data kosong, bukan kebocoran baris.
 * - Tidak ada kolom/field template biometrik di respons.
 */
uses(RefreshDatabase::class)->group('hrm');

/**
 * Izin HRM talent penuh (parent permission dari migrasi modul).
 *
 * @return list<string>
 */
function hrmTalentPermissions(): array
{
    return [
        'recruitment', 'recruitment.vacancy.create', 'recruitment.vacancy.edit', 'recruitment.vacancy.delete',
        'recruitment.applicant.create', 'recruitment.applicant.edit', 'recruitment.applicant.delete',
        'recruitment.offer.create', 'recruitment.offer.edit', 'recruitment.offer.delete',
        'performance', 'performance.cycle.create', 'performance.cycle.edit', 'performance.cycle.delete',
        'performance.indicator.create', 'performance.indicator.edit', 'performance.indicator.delete',
        'performance.appraisal.create', 'performance.appraisal.edit', 'performance.appraisal.delete',
        'shift_schedule', 'shift_schedule.pattern.create', 'shift_schedule.pattern.edit', 'shift_schedule.pattern.delete',
        'shift_schedule.rotation.create', 'shift_schedule.rotation.delete',
        'shift_schedule.swap.create', 'shift_schedule.swap.edit', 'shift_schedule.swap.delete',
        'biometric_device', 'biometric_device.create', 'biometric_device.edit', 'biometric_device.delete', 'biometric_log',
    ];
}

/**
 * Pengguna HR dengan izin penuh yang bekerja di perusahaan `$company` (cabang `$branch`).
 */
function hrmTenantActor(Company $company, Branch $branch): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    $ids = [];
    foreach (hrmTalentPermissions() as $name) {
        $ids[] = Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Dua perusahaan terpisah, masing-masing dengan cabang. Aktor berada di perusahaan A.
 *
 * @return array{own: Company, ownBranch: Branch, foreign: Company, foreignBranch: Branch, actor: User}
 */
function hrmTenantFixture(): array
{
    $own = Company::factory()->create();
    $ownBranch = Branch::factory()->create(['company_id' => $own->id]);
    $foreign = Company::factory()->create();
    $foreignBranch = Branch::factory()->create(['company_id' => $foreign->id]);

    return [
        'own' => $own,
        'ownBranch' => $ownBranch,
        'foreign' => $foreign,
        'foreignBranch' => $foreignBranch,
        'actor' => hrmTenantActor($own, $ownBranch),
    ];
}

/**
 * Karyawan di perusahaan `$company` (penempatan aktif), untuk payload FK lintas perusahaan.
 */
function hrmTenantEmployee(Company $company, Branch $branch): Employee
{
    $employee = Employee::factory()->create();

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    return $employee;
}

describe('recruitment: lintas perusahaan', function () {
    test('lowongan milik perusahaan lain -> 404 seragam di show/update/transition/destroy', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $foreign = JobVacancy::factory()->create(['company_id' => $f['foreign']->id, 'branch_id' => $f['foreignBranch']->id]);

        getJson("/api/job-vacancies/{$foreign->ulid}")->assertNotFound();
        putJson("/api/job-vacancies/{$foreign->ulid}", ['code' => 'X-1', 'title' => 'Judul', 'employment_type' => 'permanent', 'headcount' => 1])
            ->assertNotFound();
        postJson("/api/job-vacancies/{$foreign->ulid}/transition", ['status' => 'open'])->assertNotFound();
        deleteJson("/api/job-vacancies/{$foreign->ulid}")->assertNotFound();

        expect($foreign->fresh()->status)->toBe('draft');
    });

    test('daftar lowongan memfilter perusahaan lain (tidak bocor)', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $foreign = JobVacancy::factory()->create(['company_id' => $f['foreign']->id, 'code' => 'FOR-ONLY-1']);

        $ulids = collect(getJson('/api/job-vacancies')->assertOk()->json('data'))->pluck('ulid')->all();

        expect($ulids)->not->toContain($foreign->ulid);
    });

    test('pelamar dan penawaran perusahaan lain -> 404 dan daftar kosong untuk filter asing', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $vacancy = JobVacancy::factory()->create(['company_id' => $f['foreign']->id, 'branch_id' => $f['foreignBranch']->id]);
        $applicant = JobApplicant::factory()->create([
            'company_id' => $f['foreign']->id,
            'branch_id' => $f['foreignBranch']->id,
            'job_vacancy_id' => $vacancy->id,
        ]);
        $offer = JobOffer::factory()->create(['company_id' => $f['foreign']->id, 'job_applicant_id' => $applicant->id]);

        getJson("/api/job-applicants/{$applicant->ulid}")->assertNotFound();
        getJson("/api/job-offers/{$offer->ulid}")->assertNotFound();

        $list = getJson('/api/job-applicants?job_vacancy_id=' . $vacancy->id)->assertOk()->json('data');
        expect($list)->toBe([]);
    });

    test('payload lowongan dengan cabang perusahaan lain -> 403/422, tidak tersimpan', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);

        $response = postJson('/api/job-vacancies', [
            'code' => 'XCO-1',
            'title' => 'Lintas perusahaan',
            'employment_type' => 'permanent',
            'headcount' => 1,
            'branch_id' => $f['foreignBranch']->id,
        ]);

        // `branch_id` diperiksa middleware company-scope SEBELUM validasi: 403 seragam, bukan 422 `exists`.
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        $this->assertDatabaseMissing('job_vacancies', ['code' => 'XCO-1']);
    });
});

describe('performance: lintas perusahaan', function () {
    test('siklus dan penilaian perusahaan lain tidak pernah 200 (403 company scope)', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $cycle = AppraisalCycle::factory()->create(['company_id' => $f['foreign']->id, 'branch_id' => $f['foreignBranch']->id]);
        $employee = hrmTenantEmployee($f['foreign'], $f['foreignBranch']);
        $appraisal = EmployeeAppraisal::factory()->create([
            'company_id' => $f['foreign']->id,
            'branch_id' => $f['foreignBranch']->id,
            'appraisal_cycle_id' => $cycle->id,
            'employee_id' => $employee->id,
        ]);

        getJson("/api/appraisal-cycles/{$cycle->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        getJson("/api/employee-appraisals/{$appraisal->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    test('indikator KPI dan daftar penilaian tidak membocorkan perusahaan lain', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $foreignKpi = KpiIndicator::factory()->create(['company_id' => $f['foreign']->id, 'code' => 'FOR-KPI-1']);
        $cycle = AppraisalCycle::factory()->create(['company_id' => $f['foreign']->id, 'branch_id' => $f['foreignBranch']->id]);
        $employee = hrmTenantEmployee($f['foreign'], $f['foreignBranch']);
        $appraisal = EmployeeAppraisal::factory()->create([
            'company_id' => $f['foreign']->id,
            'branch_id' => $f['foreignBranch']->id,
            'appraisal_cycle_id' => $cycle->id,
            'employee_id' => $employee->id,
        ]);

        $kpiUlids = collect(getJson('/api/kpi-indicators')->assertOk()->json('data'))->pluck('ulid')->all();
        $appraisalUlids = collect(getJson('/api/employee-appraisals')->assertOk()->json('data'))->pluck('ulid')->all();

        expect($kpiUlids)->not->toContain($foreignKpi->ulid)
            ->and($appraisalUlids)->not->toContain($appraisal->ulid);
    });

    test('payload penilaian dengan siklus perusahaan lain ditolak 422 tanpa membuat penilaian', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $cycle = AppraisalCycle::factory()->create(['company_id' => $f['foreign']->id, 'branch_id' => $f['foreignBranch']->id]);
        $employee = hrmTenantEmployee($f['own'], $f['ownBranch']);

        $response = postJson('/api/employee-appraisals', [
            'appraisal_cycle_id' => $cycle->ulid,
            'employee_id' => $employee->id,
        ]);

        // `appraisal_cycle_id` bukan kunci company-scope: lolos ke validasi dan ditolak 422 (tanpa membocorkan keberadaan siklus).
        $response->assertUnprocessable();
        expect(EmployeeAppraisal::query()->where('appraisal_cycle_id', $cycle->id)->count())->toBe(0);
    });
});

describe('shift scheduling: lintas perusahaan', function () {
    test('pola, rotasi, dan pengajuan tukar milik perusahaan lain -> 404 dan tidak bocor di daftar', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $shift = WorkShift::factory()->create();
        $pattern = ShiftPattern::factory()->create([
            'company_id' => $f['foreign']->id,
            'branch_id' => $f['foreignBranch']->id,
            'cycle_days' => 1,
            'pattern' => [['day' => 1, 'work_shift_id' => $shift->id, 'is_off' => false]],
        ]);
        $employee = hrmTenantEmployee($f['foreign'], $f['foreignBranch']);
        $rotation = ShiftRotation::factory()->create([
            'company_id' => $f['foreign']->id,
            'shift_pattern_id' => $pattern->id,
            'employee_id' => $employee->id,
        ]);
        $swap = ShiftSwapRequest::factory()->create([
            'company_id' => $f['foreign']->id,
            'branch_id' => $f['foreignBranch']->id,
            'requester_employee_id' => $employee->id,
            'target_employee_id' => hrmTenantEmployee($f['foreign'], $f['foreignBranch'])->id,
            'requester_shift_id' => $shift->id,
            'status' => ShiftSwapRequest::STATUS_PENDING,
        ]);

        getJson("/api/shift-patterns/{$pattern->ulid}")->assertNotFound();
        getJson("/api/shift-rotations/{$rotation->ulid}")->assertNotFound();
        getJson("/api/shift-swap-requests/{$swap->ulid}")->assertNotFound();

        $patternUlids = collect(getJson('/api/shift-patterns')->assertOk()->json('data'))->pluck('ulid')->all();
        $swapUlids = collect(getJson('/api/shift-swap-requests')->assertOk()->json('data'))->pluck('ulid')->all();

        expect($patternUlids)->not->toContain($pattern->ulid)
            ->and($swapUlids)->not->toContain($swap->ulid);
    });

    test('persetujuan tukar shift milik perusahaan lain -> 404 dan status tidak berubah', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $shift = WorkShift::factory()->create();
        $swap = ShiftSwapRequest::factory()->create([
            'company_id' => $f['foreign']->id,
            'branch_id' => $f['foreignBranch']->id,
            'requester_employee_id' => hrmTenantEmployee($f['foreign'], $f['foreignBranch'])->id,
            'target_employee_id' => hrmTenantEmployee($f['foreign'], $f['foreignBranch'])->id,
            'requester_shift_id' => $shift->id,
            'status' => ShiftSwapRequest::STATUS_PENDING,
        ]);

        postJson("/api/shift-swap-requests/{$swap->ulid}/approve")->assertNotFound();

        expect($swap->fresh()->status)->toBe(ShiftSwapRequest::STATUS_PENDING);
    });
});

describe('biometrik: lintas perusahaan', function () {
    test('perangkat milik perusahaan lain -> 404 dan tidak bocor di daftar', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $device = BiometricDevice::factory()->create([
            'company_id' => $f['foreign']->id,
            'branch_id' => $f['foreignBranch']->id,
            'token_hash' => BiometricDeviceToken::hash('token-perusahaan-lain-uji'),
        ]);

        getJson("/api/biometric-devices/{$device->ulid}")->assertNotFound();
        putJson("/api/biometric-devices/{$device->ulid}", ['name' => 'Ubah'])->assertNotFound();

        $ulids = collect(getJson('/api/biometric-devices')->assertOk()->json('data'))->pluck('ulid')->all();

        expect($ulids)->not->toContain($device->ulid)
            ->and($device->fresh()->name)->not->toBe('Ubah');
    });

    test('log punch perusahaan lain tidak terlihat di daftar dan respons tidak memuat token atau template', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $device = BiometricDevice::factory()->create([
            'company_id' => $f['foreign']->id,
            'branch_id' => $f['foreignBranch']->id,
            'token_hash' => BiometricDeviceToken::hash('token-log-lain-uji'),
        ]);
        $log = BiometricAttendanceLog::factory()->create([
            'company_id' => $f['foreign']->id,
            'biometric_device_id' => $device->id,
            'employee_code' => 'EMP-FOREIGN',
        ]);

        $body = getJson('/api/biometric-attendance-logs')->assertOk();

        expect(collect($body->json('data'))->pluck('ulid')->all())->not->toContain($log->ulid);

        $serialized = json_encode($body->json());
        expect($serialized)->not->toContain('token_hash')
            ->and($serialized)->not->toContain('template')
            ->and($serialized)->not->toContain('fingerprint');
    });

    test('kunci template/fingerprint/face di payload perangkat tidak pernah tersimpan', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);

        foreach (['template', 'fingerprint', 'face'] as $key) {
            postJson('/api/biometric-devices', [
                'name' => 'Uji ' . $key,
                'serial_number' => 'SN-' . $key,
                $key => 'AQIDBAUG',
            ]);
        }

        $columns = array_map(fn ($c) => strtolower($c), Schema::getColumnListing('biometric_devices'));
        $forbidden = ['template', 'fingerprint', 'face', 'biometric_template', 'template_data'];
        expect(array_intersect($forbidden, $columns))->toBe([]);
    });
});

describe('absensi karyawan perusahaan lain tidak tersentuh', function () {
    test('baris absensi perusahaan lain tidak ikut berubah oleh aksi di perusahaan aktif', function () {
        $f = hrmTenantFixture();
        Sanctum::actingAs($f['actor'], ['*']);
        $employee = hrmTenantEmployee($f['foreign'], $f['foreignBranch']);
        $record = AttendanceRecord::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $f['foreignBranch']->id,
            'company_id' => $f['foreign']->id,
        ]);
        $before = $record->updated_at?->toIso8601String();

        // Aksi yang menyentuh perangkat di perusahaan aktif tidak boleh mengubah absensi perusahaan lain.
        postJson('/api/biometric-devices', ['name' => 'Mesin Uji', 'serial_number' => 'SN-ISO-1']);

        expect($record->fresh()->updated_at?->toIso8601String())->toBe($before);
    });
});

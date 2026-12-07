<?php

use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\OvertimeRequest;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

require_once __DIR__ . '/../../Support/PayrollRunFixtures.php';

uses(RefreshDatabase::class)->group('hr');

/**
 * Pengguna ESS dengan penempatan cabang aktif. Setiap tes membuat datanya sendiri (mandiri).
 *
 * @return array{user: User, employee: Employee, branch: Branch}
 */
function essPortalActor(): array
{
    $branch = Branch::factory()->create();
    $user = createTestUserWithPermissions(['ess']);
    Employment::factory()->withBranch($branch->id)->create([
        'employee_id' => $user->employee->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($user, ['*']);

    return ['user' => $user, 'employee' => $user->employee->fresh(), 'branch' => $branch];
}

it('ESS absensi memfilter per bulan dan menyertakan meta paginasi', function () {
    $actor = essPortalActor();

    foreach (['2026-10-05', '2026-11-03', '2026-11-04'] as $date) {
        AttendanceRecord::factory()->create([
            'employee_id' => $actor['employee']->id,
            'branch_id' => $actor['branch']->id,
            'attendance_date' => $date,
        ]);
    }

    $november = getJson('/api/ess/attendance?month=2026-11')->assertOk();
    expect($november->json('data'))->toHaveCount(2)
        ->and($november->json('meta.total'))->toBe(2);

    // Format bulan tidak valid diabaikan (tidak 500, tidak memfilter).
    getJson('/api/ess/attendance?month=bukan-bulan')->assertOk()->assertJsonCount(3, 'data');
    getJson('/api/ess/attendance?month[]=2026-11')->assertOk()->assertJsonCount(3, 'data');
});

it('ESS riwayat absensi tetap terbaca tanpa penempatan cabang (tanpa 422)', function () {
    $user = createTestUserWithPermissions(['ess']);
    Sanctum::actingAs($user, ['*']);
    AttendanceRecord::factory()->create([
        'employee_id' => $user->employee->id,
        'attendance_date' => '2026-11-03',
    ]);

    getJson('/api/ess/attendance')->assertOk()->assertJsonCount(1, 'data');
});

it('ESS lembur mendukung pencarian, per_page terbatas, dan meta paginasi', function () {
    $actor = essPortalActor();

    OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'reason' => 'Penutupan buku akhir bulan',
    ]);
    OvertimeRequest::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'reason' => 'Audit gudang',
    ]);

    // Pengajuan karyawan lain dengan kata kunci yang sama tidak boleh ikut muncul.
    OvertimeRequest::factory()->create([
        'employee_id' => Employee::factory()->create()->id,
        'branch_id' => $actor['branch']->id,
        'reason' => 'Penutupan buku akhir bulan',
    ]);

    $all = getJson('/api/ess/overtime-requests?per_page=1')->assertOk();
    expect($all->json('data'))->toHaveCount(1)
        ->and($all->json('meta.total'))->toBe(2)
        ->and($all->json('meta.per_page'))->toBe(1);

    $found = getJson('/api/ess/overtime-requests?search=' . rawurlencode('buku akhir'))->assertOk();
    expect($found->json('data'))->toHaveCount(1)
        ->and($found->json('data.0.reason'))->toBe('Penutupan buku akhir bulan');

    getJson('/api/ess/overtime-requests?per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 100);
});

it('ESS slip gaji menyertakan meta paginasi, mencari nomor dokumen, dan hanya run final', function () {
    payrollRunSeedReferenceData();
    $branch = Branch::factory()->create();
    $mine = payrollRunEmployee($branch, '8000000');
    $paid = payrollRunDraft($branch, 3, ['status' => PayrollRun::STATUS_PAID, 'document_number' => 'PAY-2026-ESS001']);
    $draft = payrollRunDraft($branch, 4, ['status' => PayrollRun::STATUS_DRAFT, 'document_number' => 'PAY-2026-ESS002']);

    foreach ([$paid, $draft] as $run) {
        PayrollItem::factory()->create([
            'payroll_run_id' => $run->id,
            'employee_id' => $mine['employee']->id,
            'branch_id' => $branch->id,
        ]);
    }

    $mine['employee']->permissions()->sync([
        Permission::firstOrCreate(['name' => 'ess'], ['display_name' => 'Employee Self Service'])->id,
    ]);
    Sanctum::actingAs($mine['user'], ['*']);

    $list = getJson('/api/ess/payslips')->assertOk();
    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('meta.total'))->toBe(1)
        ->and($list->json('data.0.run.document_number'))->toBe('PAY-2026-ESS001');

    getJson('/api/ess/payslips?search=ESS002')->assertOk()->assertJsonCount(0, 'data');
    getJson('/api/ess/payslips?search=ESS001')->assertOk()->assertJsonCount(1, 'data');
});

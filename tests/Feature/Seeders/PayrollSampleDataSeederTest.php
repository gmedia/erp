<?php

use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\EmployeeSalaryComponent;
use App\Models\Employment;
use App\Models\PayrollRun;
use App\Models\User;
use Database\Seeders\BpjsRateSeeder;
use Database\Seeders\PayrollComponentSeeder;
use Database\Seeders\PayrollSampleDataSeeder;
use Database\Seeders\Pph21TerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\seed;

require_once __DIR__ . '/../../Support/PayrollRunFixtures.php';

uses(RefreshDatabase::class)->group('hr');

/**
 * Prasyarat demo: approver `manager.hr@example.com` adalah karyawan aktif di cabang pertama
 * (Kantor Pusat), sedangkan run demo dibuat di Jakarta Selatan.
 *
 * @return array{branch: Branch, headOffice: Branch, approver: User}
 */
function seedPayrollDemoPrerequisites(): array
{
    seed(Pph21TerSeeder::class);
    seed(BpjsRateSeeder::class);
    seed(PayrollComponentSeeder::class);

    $approver = User::factory()->create(['email' => 'manager.hr@example.com']);

    $headOffice = Branch::factory()->create(['name' => 'Kantor Pusat']);
    $branch = Branch::factory()->create(['name' => 'Jakarta Selatan']);

    // Pengaju non-admin non-approver: SoD melarang pengaju dan approver run demo adalah orang yang sama.
    $rinaUser = User::factory()->create(['email' => 'rina.kartika@example.com']);
    $rina = Employee::factory()->create(['employee_id' => 'EMP-000001', 'name' => 'Rina Kartika', 'user_id' => $rinaUser->id]);
    $hendra = Employee::factory()->create([
        'employee_id' => 'EMP-000003',
        'name' => 'Hendra Wijaya',
        'user_id' => $approver->id,
    ]);

    foreach ([$rina, $hendra] as $employee) {
        Employment::factory()->withBranch($headOffice->id)->create([
            'employee_id' => $employee->id,
            'is_current' => true,
            'salary' => '15000000.00',
            'hire_date' => '2023-01-01',
            'termination_date' => null,
        ]);
    }

    return ['branch' => $branch, 'headOffice' => $headOffice, 'approver' => $approver];
}

it('menyemai profil, gaji, alur persetujuan, dan satu run terhitung secara idempoten', function () {
    ['branch' => $branch] = seedPayrollDemoPrerequisites();

    seed(PayrollSampleDataSeeder::class);

    $run = PayrollRun::query()
        ->where('branch_id', $branch->id)
        ->where('period_month', 11)
        ->firstOrFail();

    // Run di Jakarta Selatan berisi 2 staf cabang; profil/gaji juga disemai untuk Rina & Hendra (Kantor Pusat).
    expect($run->status)->toBe(PayrollRun::STATUS_CALCULATED)
        ->and($run->employee_count)->toBe(2)
        ->and(bccomp((string) $run->total_net_pay, '0', 2))->toBe(1)
        ->and(EmployeeHrProfile::query()->count())->toBe(4)
        ->and(EmployeeSalaryComponent::query()->count())->toBe(12)
        ->and(ApprovalFlow::query()->where('code', 'persetujuan_payroll')->count())->toBe(1);

    seed(PayrollSampleDataSeeder::class);

    expect(PayrollRun::query()->count())->toBe(8)
        ->and(PayrollRun::query()->pluck('status')->sort()->values()->all())->toBe([
            'approved', 'calculated', 'cancelled', 'draft', 'paid', 'pending_approval', 'posted', 'rejected',
        ])
        ->and(PayrollRun::query()->whereNotNull('journal_entry_id')->count())->toBe(0)
        ->and(EmployeeHrProfile::query()->count())->toBe(4)
        ->and(EmployeeSalaryComponent::query()->count())->toBe(12)
        ->and(ApprovalFlow::query()->where('code', 'persetujuan_payroll')->count())->toBe(1);
});

it('tidak menimpa profil HR yang sudah dibuat seeder absensi', function () {
    seedPayrollDemoPrerequisites();
    $rina = Employee::query()->where('employee_id', 'EMP-000001')->firstOrFail();
    EmployeeHrProfile::factory()->create([
        'employee_id' => $rina->id,
        'company_id' => null,
        'ptkp_status' => 'K/1',
        'bank_account_holder' => 'Rina Kartika',
    ]);

    seed(PayrollSampleDataSeeder::class);

    expect(EmployeeHrProfile::query()->where('employee_id', $rina->id)->value('ptkp_status'))->toBe('K/1');
});

it('run demo dapat diajukan dan disetujui manager.hr tanpa terhalang SoD', function () {
    ['branch' => $branch, 'approver' => $approver] = seedPayrollDemoPrerequisites();

    seed(PayrollSampleDataSeeder::class);

    $run = PayrollRun::query()
        ->where('branch_id', $branch->id)
        ->where('period_month', 11)
        ->firstOrFail();

    // Approver bukan penerima gaji pada run demo (karyawan aktifnya ada di cabang lain).
    expect($run->forbidsSelfApprovalUserIds())->not->toContain($approver->id);

    $submitter = payrollRunActor(['hr_payroll', 'hr_payroll.submit']);
    Sanctum::actingAs($submitter, ['*']);
    postJson("/api/payroll-runs/{$run->ulid}/submit")
        ->assertOk()->assertJsonPath('data.status', 'pending_approval');

    $approval = ApprovalRequest::query()
        ->where('approvable_type', PayrollRun::class)
        ->where('approvable_id', $run->id)
        ->firstOrFail();

    Sanctum::actingAs($approver, ['*']);
    postJson("/api/my-approvals/{$approval->id}/approve")->assertOk();

    expect($run->fresh()->status)->toBe(PayrollRun::STATUS_APPROVED);
});

it('manager.hr menyetujui run pending_approval demo lewat my-approvals tanpa 422/403 dan pengajunya bukan approver', function () {
    ['approver' => $approver] = seedPayrollDemoPrerequisites();

    seed(PayrollSampleDataSeeder::class);

    $run = PayrollRun::query()->where('status', PayrollRun::STATUS_PENDING_APPROVAL)->firstOrFail();
    $approval = ApprovalRequest::query()
        ->where('approvable_type', PayrollRun::class)
        ->where('approvable_id', $run->id)
        ->firstOrFail();

    expect($approval->submitted_by)->not->toBe($approver->id)
        ->and($approval->submitted_by)->toBe(User::query()->where('email', 'rina.kartika@example.com')->value('id'));

    Sanctum::actingAs($approver, ['*']);
    postJson("/api/my-approvals/{$approval->id}/approve")->assertOk();

    expect($run->refresh()->status)->toBe(PayrollRun::STATUS_APPROVED);
});

it('run paid memiliki approved_at < posted_at < paid_at dan persetujuan selesai dalam tahun yang sama', function () {
    seedPayrollDemoPrerequisites();

    seed(PayrollSampleDataSeeder::class);

    $paid = PayrollRun::query()->where('status', PayrollRun::STATUS_PAID)->firstOrFail();
    $approval = ApprovalRequest::query()
        ->where('approvable_type', PayrollRun::class)
        ->where('approvable_id', $paid->id)
        ->firstOrFail();

    expect($paid->approved_at->lt($paid->posted_at))->toBeTrue()
        ->and($paid->posted_at->lt($paid->paid_at))->toBeTrue()
        ->and($approval->submitted_at->lt($approval->completed_at))->toBeTrue()
        ->and($approval->completed_at->year)->toBe($paid->paid_at->year);
});

it('tidak menaruh penanda demo atau merek pada data yang terlihat pengguna', function () {
    seedPayrollDemoPrerequisites();

    seed(PayrollSampleDataSeeder::class);

    $visible = PayrollRun::query()->pluck('notes')->all();
    $visible[] = ApprovalFlow::query()->where('code', 'persetujuan_payroll')->value('name');
    $visible[] = EmployeeHrProfile::query()->value('bank_account_holder');

    foreach ($visible as $value) {
        expect(strtolower((string) $value))
            ->not->toContain('sample')
            ->not->toContain('dummy')
            ->not->toContain('lorem')
            ->not->toContain('contoh')
            ->not->toContain('gmedia');
    }
});

it('dilewati tanpa error saat data referensi payroll belum ada', function () {
    seed(PayrollSampleDataSeeder::class);

    expect(PayrollRun::query()->count())->toBe(0);
});

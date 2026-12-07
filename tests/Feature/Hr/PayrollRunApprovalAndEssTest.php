<?php

use App\Domain\Branch\BranchResolverRegistry;
use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Listeners\DispatchGenericNotification;
use App\Listeners\MirrorPayrollRunApprovalStatus;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\User;
use App\Notifiables\ApprovalEvent;
use App\Services\NotificationService;
use App\Support\DocumentNumberResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/PayrollRunFixtures.php';

uses(RefreshDatabase::class)->group('hr');

beforeEach(function () {
    payrollRunSeedReferenceData();
});

/**
 * Run terhitung dengan satu karyawan, siap diajukan.
 *
 * @return array{run: PayrollRun, branch: Branch, employee: array<string, mixed>}
 */
function calculatedRun(?Branch $branch = null, int $month = 3): array
{
    $branch ??= Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000');
    $run = payrollRunDraft($branch, $month);

    Sanctum::actingAs(payrollRunActor(['hr_payroll', 'hr_payroll.calculate']), ['*']);
    postJson("/api/payroll-runs/{$run->ulid}/calculate")->assertOk();

    return ['run' => $run->fresh(), 'branch' => $branch, 'employee' => $employee];
}

function approverFor(PayrollRun $run, User $approver): ApprovalRequest
{
    return ApprovalRequest::query()
        ->where('approvable_type', PayrollRun::class)
        ->where('approvable_id', $run->id)
        ->firstOrFail();
}

function decide(ApprovalRequest $approval, User $actor, string $path = 'approve'): TestResponse
{
    Sanctum::actingAs($actor, ['*']);
    $body = $path === 'reject' ? ['comments' => 'Perlu revisi'] : [];

    return postJson("/api/my-approvals/{$approval->id}/{$path}", $body);
}

/* -------------------------------------------------------------------------- */
/* Submit */
/* -------------------------------------------------------------------------- */

it('submit tanpa ApprovalFlow aktif ditolak 422 dan status tidak berubah', function () {
    ['run' => $run] = calculatedRun();
    Sanctum::actingAs(payrollRunActor(['hr_payroll', 'hr_payroll.submit']), ['*']);

    postJson("/api/payroll-runs/{$run->ulid}/submit")
        ->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_no_approval_flow');

    expect($run->fresh()->status)->toBe('calculated')
        ->and($run->fresh()->submitted_by)->toBeNull()
        ->and(ApprovalRequest::query()->where('approvable_type', PayrollRun::class)->count())->toBe(0);
});

it('submit hanya dari calculated dengan minimal satu item', function () {
    $branch = Branch::factory()->create();
    $approver = payrollRunActor(['hr_payroll']);
    payrollRunApprovalFlow([$approver]);
    $submitter = payrollRunActor(['hr_payroll', 'hr_payroll.submit']);
    Sanctum::actingAs($submitter, ['*']);

    $draft = payrollRunDraft($branch, 1);
    $emptyCalculated = payrollRunDraft($branch, 2, ['status' => PayrollRun::STATUS_CALCULATED]);

    postJson("/api/payroll-runs/{$draft->ulid}/submit")
        ->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');
    postJson("/api/payroll-runs/{$emptyCalculated->ulid}/submit")
        ->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');
});

it('submit memicu ApprovalFlow, mencatat pengaju, dan masuk pending_approval', function () {
    ['run' => $run] = calculatedRun();
    $approver = payrollRunActor(['hr_payroll']);
    payrollRunApprovalFlow([$approver]);
    $submitter = payrollRunActor(['hr_payroll', 'hr_payroll.submit']);
    Sanctum::actingAs($submitter, ['*']);

    postJson("/api/payroll-runs/{$run->ulid}/submit")
        ->assertOk()->assertJsonPath('data.status', 'pending_approval');

    expect($run->fresh()->submitted_by)->toBe($submitter->id)
        ->and(approverFor($run, $approver)->status)->toBe('pending');
});

/* -------------------------------------------------------------------------- */
/* SoD & alur persetujuan */
/* -------------------------------------------------------------------------- */

it('SoD: pengaju dan penerima gaji tidak boleh menyetujui, approver lain boleh', function () {
    ['run' => $run, 'employee' => $employee] = calculatedRun();
    $submitter = payrollRunActor(['hr_payroll', 'hr_payroll.submit']);
    $other = payrollRunActor(['hr_payroll']);
    payrollRunApprovalFlow([$submitter, $employee['user'], $other]);
    Sanctum::actingAs($submitter, ['*']);
    postJson("/api/payroll-runs/{$run->ulid}/submit")->assertOk();
    $approval = approverFor($run, $submitter);

    expect($run->fresh()->forbidsSelfApprovalUserIds())
        ->toContain($submitter->id, $employee['user']->id)
        ->not->toContain($other->id);

    // Pengaju (langkah 1) ditolak.
    decide($approval, $submitter)->assertForbidden();
    expect($run->fresh()->status)->toBe('pending_approval');
});

it('SoD: penerima gaji ditolak pada langkah miliknya meski langkah sebelumnya selesai', function () {
    ['run' => $run, 'employee' => $employee] = calculatedRun();
    $submitter = payrollRunActor(['hr_payroll', 'hr_payroll.submit']);
    $first = payrollRunActor(['hr_payroll']);
    payrollRunApprovalFlow([$first, $employee['user']]);
    Sanctum::actingAs($submitter, ['*']);
    postJson("/api/payroll-runs/{$run->ulid}/submit")->assertOk();
    $approval = approverFor($run, $first);

    decide($approval, $first)->assertOk();
    expect($run->fresh()->status)->toBe('pending_approval')
        ->and($approval->fresh()->status)->toBe('in_progress');

    decide($approval->fresh(), $employee['user'])->assertForbidden();
    expect($run->fresh()->status)->toBe('pending_approval');
});

it('SoD: inbox my-approvals (pending & all) menyembunyikan langkah payroll dari pengaju dan penerima gaji, tetap tampil untuk approver lain', function () {
    ['run' => $run, 'employee' => $employee] = calculatedRun();
    $submitter = payrollRunActor(['hr_payroll', 'hr_payroll.submit']);
    $other = payrollRunActor(['hr_payroll']);
    $flow = payrollRunApprovalFlow([$other]);
    Sanctum::actingAs($submitter, ['*']);
    postJson("/api/payroll-runs/{$run->ulid}/submit")->assertOk();
    $approval = approverFor($run, $submitter);
    $step = ApprovalRequestStep::query()->where('approval_request_id', $approval->id)->firstOrFail();
    $flowStep = $flow->steps()->firstOrFail();

    $inboxIds = function (User $user, string $bucket) {
        Sanctum::actingAs($user, ['*']);

        return collect(getJson('/api/my-approvals')->assertOk()->json($bucket))->pluck('id')->all();
    };

    // Approver lain yang berhak tetap melihat langkahnya.
    expect($inboxIds($other, 'pending'))->toContain($step->id)
        ->and($inboxIds($other, 'all'))->toContain($step->id);

    // Pengaju & penerima gaji ditetapkan sebagai approver langkah, tetapi SoD menyembunyikannya.
    foreach ([$submitter, $employee['user']] as $forbidden) {
        $flowStep->update(['approver_user_id' => $forbidden->id]);

        expect($inboxIds($forbidden, 'pending'))->not->toContain($step->id)
            ->and($inboxIds($forbidden, 'all'))->not->toContain($step->id);
    }
});

it('multi-step: langkah non-final tetap pending_approval, langkah final menyetujui run', function () {
    ['run' => $run] = calculatedRun();
    $submitter = payrollRunActor(['hr_payroll', 'hr_payroll.submit']);
    $first = payrollRunActor(['hr_payroll']);
    $second = payrollRunActor(['hr_payroll']);
    payrollRunApprovalFlow([$first, $second]);
    Sanctum::actingAs($submitter, ['*']);
    postJson("/api/payroll-runs/{$run->ulid}/submit")->assertOk();
    $approval = approverFor($run, $first);

    decide($approval, $first)->assertOk();
    expect($run->fresh()->status)->toBe('pending_approval')
        ->and($run->fresh()->approved_at)->toBeNull();

    decide($approval->fresh(), $second)->assertOk();
    $fresh = $run->fresh();
    expect($fresh->status)->toBe('approved')
        ->and($fresh->approved_by)->toBe($second->id)
        ->and($fresh->approved_at)->not->toBeNull();
});

it('penolakan approver menjadikan run rejected, lalu dapat dihitung ulang', function () {
    ['run' => $run] = calculatedRun();
    $submitter = payrollRunActor(['hr_payroll', 'hr_payroll.submit', 'hr_payroll.calculate']);
    $approver = payrollRunActor(['hr_payroll']);
    payrollRunApprovalFlow([$approver]);
    Sanctum::actingAs($submitter, ['*']);
    postJson("/api/payroll-runs/{$run->ulid}/submit")->assertOk();

    decide(approverFor($run, $approver), $approver, 'reject')->assertOk();
    expect($run->fresh()->status)->toBe('rejected');

    Sanctum::actingAs($submitter, ['*']);
    postJson("/api/payroll-runs/{$run->ulid}/calculate")->assertOk()->assertJsonPath('data.status', 'calculated');
});

it('cancel pada pending_approval membatalkan approval dan tidak dibangkitkan listener', function () {
    ['run' => $run] = calculatedRun();
    $submitter = payrollRunActor(['hr_payroll', 'hr_payroll.submit', 'hr_payroll.edit']);
    $approver = payrollRunActor(['hr_payroll']);
    payrollRunApprovalFlow([$approver, payrollRunActor(['hr_payroll'])]);
    Sanctum::actingAs($submitter, ['*']);
    postJson("/api/payroll-runs/{$run->ulid}/submit")->assertOk();
    $approval = approverFor($run, $approver);

    postJson("/api/payroll-runs/{$run->ulid}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect($approval->fresh()->status)->toBe('cancelled')
        ->and($approval->fresh()->completed_at)->not->toBeNull()
        ->and(ApprovalRequestStep::query()->where('approval_request_id', $approval->id)->where('status', 'pending')->count())->toBe(0);

    app(MirrorPayrollRunApprovalStatus::class)->handle(new ApprovalRequestApproved($approval->fresh(), $approver->id, true));
    expect($run->fresh()->status)->toBe('cancelled');

    app(MirrorPayrollRunApprovalStatus::class)->handle(new ApprovalRequestRejected($approval->fresh(), $approver->id, 'x'));
    expect($run->fresh()->status)->toBe('cancelled');
});

it('listener mengabaikan approvable lain dan run yang sudah tidak pending', function () {
    $branch = Branch::factory()->create();
    $run = payrollRunDraft($branch, 3, ['status' => PayrollRun::STATUS_CALCULATED]);
    $foreign = ApprovalRequest::factory()->create(['approvable_type' => 'App\Models\Customer', 'approvable_id' => 1]);
    $approval = ApprovalRequest::factory()->create([
        'approvable_type' => PayrollRun::class, 'approvable_id' => $run->id, 'status' => 'approved',
    ]);

    app(MirrorPayrollRunApprovalStatus::class)->handle(new ApprovalRequestApproved($foreign, 1, true));
    app(MirrorPayrollRunApprovalStatus::class)->handle(new ApprovalRequestApproved($approval, 1, true));
    app(MirrorPayrollRunApprovalStatus::class)->handle(new ApprovalRequestRejected($approval, 1, 'x'));

    expect($run->fresh()->status)->toBe('calculated');
});

/* -------------------------------------------------------------------------- */
/* Lima registry polimorfik */
/* -------------------------------------------------------------------------- */

it('registry: branch resolver, nomor dokumen, tautan notifikasi ULID, dan riwayat approval', function () {
    $branch = Branch::factory()->create();
    $run = payrollRunDraft($branch, 3, ['status' => PayrollRun::STATUS_PENDING_APPROVAL]);
    $approval = ApprovalRequest::factory()->create([
        'approvable_type' => PayrollRun::class, 'approvable_id' => $run->id, 'status' => 'pending',
    ]);

    expect(app(BranchResolverRegistry::class)->isRegistered(PayrollRun::class))->toBeTrue()
        ->and(app(BranchResolverRegistry::class)->resolve($run))->toBe($branch->id)
        ->and(app(DocumentNumberResolver::class)->resolve(PayrollRun::class, $run->id))->toBe($run->document_number);

    $captured = [];
    $service = Mockery::mock(NotificationService::class);
    $service->shouldReceive('send')->once()->andReturnUsing(function (ApprovalEvent $event) use (&$captured): void {
        $captured[] = $event->targetUrl();
    });
    (new DispatchGenericNotification($service))->handle(new ApprovalRequestRejected($approval, 1, 'Tolak'));
    expect($captured)->toBe(["/hr/payroll-runs/{$run->ulid}"]);

    Sanctum::actingAs(payrollRunActor(['hr_payroll']), ['*']);
    $byUlid = getJson("/api/entity-states/payroll_run/{$run->ulid}/approvals")->assertOk();
    $byId = getJson("/api/entity-states/payroll_run/{$run->id}/approvals")->assertOk();

    expect($byUlid->json('data'))->toHaveCount(1)
        ->and($byUlid->json('data.0.id'))->toBe($approval->id)
        ->and($byId->json('data'))->toHaveCount(1);
});

/* -------------------------------------------------------------------------- */
/* ESS slip gaji */
/* -------------------------------------------------------------------------- */

it('ESS: hanya run approved/posted/paid yang tampil dan resolusi karyawan dari sesi', function () {
    $branch = Branch::factory()->create();
    $mine = payrollRunEmployee($branch, '8000000');
    $other = payrollRunEmployee($branch, '9000000');
    $statuses = ['draft', 'calculated', 'pending_approval', 'rejected', 'cancelled', 'approved', 'posted', 'paid'];
    $itemsByStatus = [];

    foreach ($statuses as $index => $status) {
        $run = payrollRunDraft($branch, $index + 1, ['status' => $status]);
        $itemsByStatus[$status] = PayrollItem::factory()->create([
            'payroll_run_id' => $run->id, 'employee_id' => $mine['employee']->id, 'branch_id' => $branch->id,
        ]);
        PayrollItem::factory()->create([
            'payroll_run_id' => $run->id, 'employee_id' => $other['employee']->id, 'branch_id' => $branch->id,
        ]);
    }

    $mine['employee']->permissions()->sync([
        Permission::firstOrCreate(['name' => 'ess'], ['display_name' => 'Employee Self Service'])->id,
    ]);
    Sanctum::actingAs($mine['user'], ['*']);
    $list = getJson('/api/ess/payslips?employee_id=' . $other['employee']->id)->assertOk();

    expect($list->json('data'))->toHaveCount(3)
        ->and(collect($list->json('data'))->pluck('employee_id')->unique()->all())->toBe([$mine['employee']->id])
        ->and(collect($list->json('data'))->pluck('run.status')->sort()->values()->all())->toBe(['approved', 'paid', 'posted']);

    foreach (['approved', 'posted', 'paid'] as $status) {
        getJson("/api/ess/payslips/{$itemsByStatus[$status]->ulid}")->assertOk()
            ->assertJsonPath('data.employee_id', $mine['employee']->id)
            ->assertJsonPath('run.status', $status);
    }

    foreach (['draft', 'calculated', 'pending_approval', 'rejected', 'cancelled'] as $status) {
        getJson("/api/ess/payslips/{$itemsByStatus[$status]->ulid}")->assertNotFound();
    }
});

it('ESS: slip milik karyawan lain menghasilkan 404 (IDOR) dan data selalu masked', function () {
    $branch = Branch::factory()->create();
    $mine = payrollRunEmployee($branch, '8000000');
    $other = payrollRunEmployee($branch, '9000000');
    $run = payrollRunDraft($branch, 3, ['status' => PayrollRun::STATUS_PAID]);
    $myItem = PayrollItem::factory()->create(['payroll_run_id' => $run->id, 'employee_id' => $mine['employee']->id, 'branch_id' => $branch->id]);
    $otherItem = PayrollItem::factory()->create(['payroll_run_id' => $run->id, 'employee_id' => $other['employee']->id, 'branch_id' => $branch->id]);

    Sanctum::actingAs($mine['user'], ['*']);
    $mine['employee']->permissions()->sync([
        Permission::firstOrCreate(['name' => 'ess'], ['display_name' => 'Employee Self Service'])->id,
        Permission::firstOrCreate(['name' => 'hr_payroll.view_sensitive'], ['display_name' => 'View Sensitive'])->id,
    ]);

    getJson("/api/ess/payslips/{$otherItem->ulid}")->assertNotFound();
    getJson('/api/ess/payslips/bukan-ulid')->assertNotFound();

    $own = getJson("/api/ess/payslips/{$myItem->ulid}")->assertOk();
    expect($own->json('data.bank_account_number'))->toBe('******7890')
        ->and($own->json('data.nik'))->toBe('************1234')
        ->and($own->json('data.lines'))->toBeArray();
});

it('ESS: pengguna tanpa karyawan atau tanpa izin ess mendapat 403', function () {
    $orphan = User::factory()->create();
    expect(Employee::query()->where('user_id', $orphan->id)->exists())->toBeFalse();

    Sanctum::actingAs($orphan, ['*']);
    getJson('/api/ess/payslips')->assertForbidden();

    $branch = Branch::factory()->create();
    $item = PayrollItem::factory()->create([
        'payroll_run_id' => payrollRunDraft($branch, 3, ['status' => PayrollRun::STATUS_PAID])->id,
        'branch_id' => $branch->id,
    ]);

    Sanctum::actingAs(payrollRunActor(['hr_payroll']), ['*']);
    getJson('/api/ess/payslips')->assertForbidden();
    getJson("/api/ess/payslips/{$item->ulid}")->assertForbidden();
});

it('ESS: karyawan dengan izin ess tanpa data slip menerima daftar kosong', function () {
    Sanctum::actingAs(payrollRunActor(['ess']), ['*']);

    getJson('/api/ess/payslips')->assertOk()->assertJsonCount(0, 'data');
});

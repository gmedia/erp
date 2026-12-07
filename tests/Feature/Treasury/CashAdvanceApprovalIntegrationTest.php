<?php

use App\Actions\Approvals\ApproveApprovalRequestAction;
use App\Actions\Approvals\CancelApprovalRequestsForEntityAction;
use App\Domain\Branch\BranchResolverRegistry;
use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Exceptions\ApiErrorException;
use App\Listeners\DispatchGenericNotification;
use App\Listeners\MirrorCashAdvanceApprovalStatus;
use App\Listeners\MirrorExpenseClaimApprovalStatus;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\CashAdvance;
use App\Models\Employment;
use App\Models\ExpenseClaim;
use App\Models\User;
use App\Support\DocumentNumberResolver;
use Database\Factories\CashAdvanceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('treasury');

/*
 * Integrasi approval Treasury (T3B-PR2, #1049): SoD end-to-end di ApproveApprovalRequestAction, listener
 * Mirror (rejected, intermediate, non-resurrection), CancelApprovalRequestsForEntityAction, dan registri
 * (BranchResolverRegistry, DocumentNumberResolver, notifikasi ULID, EntityApprovalHistoryController).
 * Setiap test membangun datanya sendiri.
 */

function approvalUser(Branch $branch, array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    return $user;
}

function approvalPendingAdvance(Branch $branch, array $overrides = []): CashAdvance
{
    return CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_PENDING_APPROVAL,
        ...$overrides,
    ]);
}

function approvalPendingClaim(Branch $branch, array $overrides = []): ExpenseClaim
{
    return ExpenseClaim::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => ExpenseClaim::STATUS_PENDING_APPROVAL,
        ...$overrides,
    ]);
}

/**
 * Approval request + satu step pending untuk dokumen, dipegang $approver.
 */
function approvalRequestFor(object $document, User $submitter, User $approver, string $status = 'pending'): ApprovalRequest
{
    $flowStep = ApprovalFlowStep::factory()->create([
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);

    $request = ApprovalRequest::factory()->create([
        'approvable_type' => $document::class,
        'approvable_id' => $document->id,
        'status' => $status,
        'current_step_order' => 1,
        'submitted_by' => $submitter->id,
    ]);

    ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    return $request;
}

test('SoD end-to-end: pengaju uang muka ditolak menyetujui lewat ApproveApprovalRequestAction (403)', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['cash_advance', 'cash_advance.create']);

    $advance = approvalPendingAdvance($branch, ['created_by' => $submitter->id]);
    $request = approvalRequestFor($advance, $submitter, $submitter);
    $step = $request->steps()->firstOrFail();

    try {
        app(ApproveApprovalRequestAction::class)->execute($request, $step, $submitter->id, null);
        $this->fail('Persetujuan sendiri harus ditolak.');
    } catch (ApiErrorException $e) {
        // Kunci treasury.* hanya dipakai petty cash di ApproveApprovalRequestAction; approvable lain memakai approval.*.
        expect($e->getStatusCode())->toBe(403)
            ->and($e->errorCode)->toBe('approval.self_approval_forbidden');
    }

    expect($step->fresh()->status)->toBe('pending')
        ->and($advance->fresh()->status)->toBe(CashAdvance::STATUS_PENDING_APPROVAL);
});

test('SoD end-to-end: karyawan penerima uang muka (beneficiary) ditolak menyetujui (403)', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['cash_advance', 'cash_advance.create']);
    $beneficiary = approvalUser($branch, ['cash_advance', 'cash_advance.approve']);

    $advance = approvalPendingAdvance($branch, [
        'employee_id' => $beneficiary->employee->id,
        'created_by' => $submitter->id,
    ]);
    $request = approvalRequestFor($advance, $submitter, $beneficiary);
    $step = $request->steps()->firstOrFail();

    expect(fn () => app(ApproveApprovalRequestAction::class)->execute($request, $step, $beneficiary->id, null))
        ->toThrow(ApiErrorException::class);

    expect($advance->fresh()->status)->toBe(CashAdvance::STATUS_PENDING_APPROVAL);
});

test('SoD end-to-end: pengaju dan karyawan pemohon klaim ditolak menyetujui', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['expense_claim', 'expense_claim.create']);
    $beneficiary = approvalUser($branch, ['expense_claim']);

    $claim = approvalPendingClaim($branch, [
        'employee_id' => $beneficiary->employee->id,
        'created_by' => $submitter->id,
    ]);

    foreach ([$submitter, $beneficiary] as $blocked) {
        $request = approvalRequestFor($claim, $submitter, $blocked);
        $step = $request->steps()->firstOrFail();

        expect(fn () => app(ApproveApprovalRequestAction::class)->execute($request, $step, $blocked->id, null))
            ->toThrow(ApiErrorException::class);
    }

    expect($claim->fresh()->status)->toBe(ExpenseClaim::STATUS_PENDING_APPROVAL);
});

test('Mirror uang muka: reject mengembalikan ke draft dengan alasan, final approve menjadi approved', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['cash_advance']);
    $approver = approvalUser($branch, ['cash_advance.approve']);
    $listener = app(MirrorCashAdvanceApprovalStatus::class);

    $rejected = approvalPendingAdvance($branch);
    $listener->handle(new ApprovalRequestRejected(approvalRequestFor($rejected, $submitter, $approver), $approver->id, 'Anggaran habis'));

    expect($rejected->fresh()->status)->toBe(CashAdvance::STATUS_DRAFT)
        ->and($rejected->fresh()->rejection_reason)->toBe('Anggaran habis');

    $approved = approvalPendingAdvance($branch);
    $listener->handle(new ApprovalRequestApproved(approvalRequestFor($approved, $submitter, $approver), $approver->id, true));

    expect($approved->fresh()->status)->toBe(CashAdvance::STATUS_APPROVED)
        ->and($approved->fresh()->approved_by)->toBe($approver->id);
});

test('Mirror uang muka: persetujuan perantara (in_progress) tidak mengubah status', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['cash_advance']);
    $approver = approvalUser($branch, ['cash_advance.approve']);

    $advance = approvalPendingAdvance($branch);
    $request = approvalRequestFor($advance, $submitter, $approver, 'in_progress');

    app(MirrorCashAdvanceApprovalStatus::class)->handle(new ApprovalRequestApproved($request, $approver->id, false));

    expect($advance->fresh()->status)->toBe(CashAdvance::STATUS_PENDING_APPROVAL)
        ->and($advance->fresh()->approved_by)->toBeNull();
});

test('Mirror uang muka: dokumen cancelled tidak dibangkitkan oleh event approval (non-resurrection)', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['cash_advance']);
    $approver = approvalUser($branch, ['cash_advance.approve']);

    $advance = approvalPendingAdvance($branch, ['status' => CashAdvance::STATUS_CANCELLED]);
    $request = approvalRequestFor($advance, $submitter, $approver);

    app(MirrorCashAdvanceApprovalStatus::class)->handle(new ApprovalRequestApproved($request, $approver->id, true));
    app(MirrorCashAdvanceApprovalStatus::class)->handle(new ApprovalRequestRejected($request, $approver->id, 'Terlambat'));

    expect($advance->fresh()->status)->toBe(CashAdvance::STATUS_CANCELLED);
});

test('Mirror klaim: reject menjadi rejected, final approve menjadi approved, perantara diabaikan', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['expense_claim']);
    $approver = approvalUser($branch, ['expense_claim']);
    $listener = app(MirrorExpenseClaimApprovalStatus::class);

    $rejected = approvalPendingClaim($branch);
    $listener->handle(new ApprovalRequestRejected(approvalRequestFor($rejected, $submitter, $approver), $approver->id, 'Kwitansi tidak lengkap'));

    expect($rejected->fresh()->status)->toBe(ExpenseClaim::STATUS_REJECTED)
        ->and($rejected->fresh()->rejection_reason)->toBe('Kwitansi tidak lengkap');

    $intermediate = approvalPendingClaim($branch);
    $listener->handle(new ApprovalRequestApproved(approvalRequestFor($intermediate, $submitter, $approver, 'in_progress'), $approver->id, false));

    expect($intermediate->fresh()->status)->toBe(ExpenseClaim::STATUS_PENDING_APPROVAL);

    $approved = approvalPendingClaim($branch);
    $listener->handle(new ApprovalRequestApproved(approvalRequestFor($approved, $submitter, $approver), $approver->id, true));

    expect($approved->fresh()->status)->toBe(ExpenseClaim::STATUS_APPROVED)
        ->and($approved->fresh()->approved_by)->toBe($approver->id);
});

test('Mirror klaim: klaim cancelled tidak dibangkitkan dan listener mengabaikan tipe lain', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['expense_claim']);
    $approver = approvalUser($branch, ['expense_claim']);
    $listener = app(MirrorExpenseClaimApprovalStatus::class);

    $claim = approvalPendingClaim($branch, ['status' => ExpenseClaim::STATUS_CANCELLED]);
    $listener->handle(new ApprovalRequestApproved(approvalRequestFor($claim, $submitter, $approver), $approver->id, true));

    expect($claim->fresh()->status)->toBe(ExpenseClaim::STATUS_CANCELLED);

    // Event milik uang muka tidak boleh menyentuh klaim (approvable_type berbeda).
    $pending = approvalPendingClaim($branch);
    $advance = approvalPendingAdvance($branch);
    $listener->handle(new ApprovalRequestApproved(approvalRequestFor($advance, $submitter, $approver), $approver->id, true));

    expect($pending->fresh()->status)->toBe(ExpenseClaim::STATUS_PENDING_APPROVAL);
});

test('CancelApprovalRequestsForEntityAction membatalkan request aktif dan melewati langkah pending', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['cash_advance']);
    $approver = approvalUser($branch, ['cash_advance.approve']);

    $advance = approvalPendingAdvance($branch);
    $active = approvalRequestFor($advance, $submitter, $approver, 'in_progress');
    $done = approvalRequestFor($advance, $submitter, $approver, 'approved');

    app(CancelApprovalRequestsForEntityAction::class)->execute(CashAdvance::class, (int) $advance->id);

    expect($active->fresh()->status)->toBe('cancelled')
        ->and($active->steps()->first()->status)->toBe('skipped')
        ->and($done->fresh()->status)->toBe('approved');
});

test('registri: BranchResolverRegistry dan DocumentNumberResolver mengenali uang muka dan klaim', function () {
    $branch = Branch::factory()->create();
    $advance = approvalPendingAdvance($branch);
    $claim = approvalPendingClaim($branch);

    $registry = app(BranchResolverRegistry::class);
    $numbers = app(DocumentNumberResolver::class);

    expect($registry->isRegistered(CashAdvance::class))->toBeTrue()
        ->and($registry->isRegistered(ExpenseClaim::class))->toBeTrue()
        ->and($registry->resolve($advance))->toBe($branch->id)
        ->and($registry->resolve($claim))->toBe($branch->id)
        ->and($numbers->resolve(CashAdvance::class, $advance->id))->toBe($advance->advance_number)
        ->and($numbers->resolve(ExpenseClaim::class, $claim->id))->toBe($claim->claim_number);
});

test('EntityApprovalHistoryController menerima cash_advance dan expense_claim dengan ULID', function () {
    $branch = Branch::factory()->create();
    // Endpoint riwayat approval dijaga entity-state-permission: izin `pipeline` (cash_advance/expense_claim belum dipetakan).
    $submitter = approvalUser($branch, ['pipeline']);
    $approver = approvalUser($branch, ['cash_advance.approve']);
    Sanctum::actingAs($submitter, ['*']);

    $advance = approvalPendingAdvance($branch);
    $claim = approvalPendingClaim($branch);
    $advanceRequest = approvalRequestFor($advance, $submitter, $approver);
    approvalRequestFor($claim, $submitter, $approver);

    $advanceHistory = getJson('/api/entity-states/cash_advance/' . $advance->ulid . '/approvals');
    $claimHistory = getJson('/api/entity-states/expense_claim/' . $claim->ulid . '/approvals');

    $advanceHistory->assertOk();
    $claimHistory->assertOk();
    expect(collect($advanceHistory->json('data'))->pluck('id')->all())->toContain($advanceRequest->id);

    getJson('/api/entity-states/tidak_dikenal/1/approvals')->assertStatus(400);
});

test('notifikasi approval mengarah ke URL berbasis ULID untuk uang muka dan klaim', function () {
    $branch = Branch::factory()->create();
    $submitter = approvalUser($branch, ['cash_advance']);
    $approver = approvalUser($branch, ['cash_advance.approve']);

    $advance = approvalPendingAdvance($branch);
    $claim = approvalPendingClaim($branch);

    $listener = app(DispatchGenericNotification::class);
    $method = new ReflectionMethod($listener, 'targetUrlFor');
    $method->setAccessible(true);

    expect($method->invoke($listener, approvalRequestFor($advance, $submitter, $approver)))
        ->toBe('/cash-advances/' . $advance->ulid)
        ->and($method->invoke($listener, approvalRequestFor($claim, $submitter, $approver)))
        ->toBe('/expense-claims/' . $claim->ulid);
});

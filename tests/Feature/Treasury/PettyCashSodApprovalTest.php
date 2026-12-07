<?php

use App\Actions\Approvals\ResolveApprovalStepActorAction;
use App\Models\Account;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Employment;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('treasury');

/**
 * Tes SoD terpusat (EnforcesApprovalSoD, B2). Mandiri: membangun COA, cabang, dana,
 * transaksi, dan approval request sendiri di setiap test.
 */
beforeEach(function () {
    $this->seed(CoaSeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $this->branch = Branch::factory()->create();

    $this->creator = createTestUserWithPermissions(['petty_cash', 'petty_cash.create', 'petty_cash.post']);
    $this->approver = createTestUserWithPermissions(['petty_cash', 'petty_cash.post']);

    $this->fund = PettyCashFund::factory()->create([
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'gl_account_id' => Account::query()->where('coa_version_id', $coa->id)->where('code', '11120')->value('id'),
        'imprest_limit' => '5000000.00',
        'current_balance' => '0.00',
    ]);

    $this->transaction = PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $this->fund->id,
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'created_by' => $this->creator->id,
        'status' => PettyCashTransaction::STATUS_DRAFT,
    ]);

    // Pembuat juga disiapkan sebagai approver step (kasus yang harus DITOLAK oleh SoD).
    $flowStep = ApprovalFlowStep::factory()->create([
        'approver_type' => 'user',
        'approver_user_id' => $this->creator->id,
    ]);

    $this->request = ApprovalRequest::factory()->create([
        'approvable_type' => PettyCashTransaction::class,
        'approvable_id' => $this->transaction->id,
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => $this->creator->id,
    ]);

    $this->step = ApprovalRequestStep::factory()->create([
        'approval_request_id' => $this->request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);
});

/**
 * Mengikat user ke cabang lewat Employment aktif, agar scope cabang meloloskan request.
 */
function sodBindToBranch(User $user, Branch $branch): void
{
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $branch->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);
}

test('creator cannot approve their own petty cash request via my-approvals (403)', function () {
    sodBindToBranch($this->creator, $this->branch);
    Sanctum::actingAs($this->creator, ['*']);

    postJson("/api/my-approvals/{$this->request->id}/approve")
        ->assertStatus(403);

    expect($this->step->fresh()->status)->toBe('pending');
});

test('central SoD resolver refuses the creator as actor on a petty cash request', function () {
    $resolved = app(ResolveApprovalStepActorAction::class)
        ->execute($this->request, $this->creator->id);

    expect($resolved)->toBeNull();
});

test('self-approval-forbidden petty cash request is hidden from the pending inbox', function () {
    sodBindToBranch($this->creator, $this->branch);
    Sanctum::actingAs($this->creator, ['*']);

    $pendingIds = ApprovalRequestStep::query()
        ->pendingInboxForUser($this->creator->id)
        ->pluck('id')
        ->all();

    expect($pendingIds)->not->toContain($this->step->id);
});

test('petty cash step stays visible in inbox for a non-creator approver', function () {
    // Approver lain (bukan pembuat) tetap melihat step di inbox tertunda.
    $otherFlowStep = ApprovalFlowStep::factory()->create([
        'approver_type' => 'user',
        'approver_user_id' => $this->approver->id,
    ]);
    $this->step->update(['approval_flow_step_id' => $otherFlowStep->id]);

    $pendingIds = ApprovalRequestStep::query()
        ->pendingInboxForUser($this->approver->id)
        ->pluck('id')
        ->all();

    expect($pendingIds)->toContain($this->step->id);
});

test('entity approval history returns 200 for a petty cash transaction ulid with pipeline access', function () {
    $auditor = createTestUserWithPermissions(['pipeline']);
    sodBindToBranch($auditor, $this->branch);
    Sanctum::actingAs($auditor, ['*']);

    getJson("/api/entity-states/petty_cash_transaction/{$this->transaction->ulid}/approvals")
        ->assertOk()
        ->assertJsonStructure(['data']);
});

test('entity approval history is forbidden for a petty_cash-only user without pipeline access', function () {
    sodBindToBranch($this->creator, $this->branch);
    Sanctum::actingAs($this->creator, ['*']);

    getJson("/api/entity-states/petty_cash_transaction/{$this->transaction->ulid}/approvals")
        ->assertStatus(403);
});

<?php

use App\Actions\Approvals\ResolveApprovalStepActorAction;
use App\Actions\EntityStates\EvaluateGuardAction;
use App\Actions\EntityStates\ExecuteTransitionActionsAction;
use App\Assistant\AssistantSettings;
use App\Contracts\EnforcesApprovalSoD;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\Permission;
use App\Models\Pipeline;
use App\Models\PipelineState;
use App\Models\PipelineTransition;
use App\Models\PipelineTransitionAction;
use App\Models\PurchaseOrder;
use App\Models\SalesQuotation;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\AssistantConnectionTester;
use App\Services\Assistant\Llm\AssistantUrlGuard;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Llm\LlmClientException;
use App\Services\Assistant\Llm\OpenAiCompatibleClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('security-1180');

/**
 * User + karyawan + employment di cabang $branch (perusahaan mengikuti cabang) dengan izin tertentu.
 *
 * @param  list<string>  $permissions
 */
function sec1180User(Branch $branch, array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
    ]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(['name' => $name], ['display_name' => $name])->id;
    }
    $employee->permissions()->sync($ids);

    return $user->fresh();
}

function sec1180OtherCompanyBranch(): Branch
{
    $company = Company::factory()->create();

    return Branch::factory()->create(['company_id' => $company->id]);
}

function sec1180DelegationPayload(User $delegator, User $delegate): array
{
    return [
        'delegator_user_id' => $delegator->id,
        'delegate_user_id' => $delegate->id,
        'start_date' => now()->toDateString(),
        'end_date' => now()->addDays(3)->toDateString(),
        'is_active' => true,
    ];
}

/* ------------------------------------------------------------------ */
/* (a) Delegasi persetujuan */
/* ------------------------------------------------------------------ */

it('a: non-admin tidak boleh membuat delegasi atas nama approver lain (403)', function () {
    $branch = Branch::factory()->create();
    $attacker = sec1180User($branch, ['approval_delegation', 'approval_delegation.create']);
    $victim = sec1180User($branch);
    $accomplice = sec1180User($branch);

    Sanctum::actingAs($attacker, ['*']);

    postJson('/api/approval-delegations', sec1180DelegationPayload($victim, $accomplice))->assertForbidden();
    expect(ApprovalDelegation::query()->count())->toBe(0);

    // Mendelegasikan haknya sendiri tetap boleh.
    postJson('/api/approval-delegations', sec1180DelegationPayload($attacker, $accomplice))->assertCreated();
});

it('a: delegate lintas perusahaan ditolak 403 walau delegator = diri sendiri', function () {
    $branch = Branch::factory()->create();
    $user = sec1180User($branch, ['approval_delegation', 'approval_delegation.create']);
    $foreign = sec1180User(sec1180OtherCompanyBranch());

    Sanctum::actingAs($user, ['*']);

    postJson('/api/approval-delegations', sec1180DelegationPayload($user, $foreign))->assertForbidden();
});

it('a: admin manage_all boleh atas nama orang lain hanya di perusahaan aktif', function () {
    $branch = Branch::factory()->create();
    $admin = sec1180User($branch, ['approval_delegation', 'approval_delegation.create', 'approval_delegation.manage_all']);
    $colleague = sec1180User($branch);
    $other = sec1180User($branch);
    $foreign = sec1180User(sec1180OtherCompanyBranch());

    Sanctum::actingAs($admin, ['*']);

    postJson('/api/approval-delegations', sec1180DelegationPayload($colleague, $other))->assertCreated();
    postJson('/api/approval-delegations', sec1180DelegationPayload($foreign, $other))->assertForbidden();
});

it('a: non-admin tidak dapat melihat/mengubah delegasi orang lain (404) dan index hanya milik sendiri', function () {
    $branch = Branch::factory()->create();
    $user = sec1180User($branch, ['approval_delegation', 'approval_delegation.edit', 'approval_delegation.delete']);
    $a = sec1180User($branch);
    $b = sec1180User($branch);
    $foreignDelegation = ApprovalDelegation::factory()->create(['delegator_user_id' => $a->id, 'delegate_user_id' => $b->id]);
    $own = ApprovalDelegation::factory()->create(['delegator_user_id' => $user->id, 'delegate_user_id' => $a->id]);

    Sanctum::actingAs($user, ['*']);

    getJson("/api/approval-delegations/{$foreignDelegation->id}")->assertNotFound();
    putJson("/api/approval-delegations/{$foreignDelegation->id}", ['reason' => 'hijack'])->assertNotFound();
    $this->deleteJson("/api/approval-delegations/{$foreignDelegation->id}")->assertNotFound();

    $ids = collect(getJson('/api/approval-delegations?per_page=50')->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toBe([$own->id]);
});

it('a: update tidak dapat mengalihkan delegator ke approver lain', function () {
    $branch = Branch::factory()->create();
    $user = sec1180User($branch, ['approval_delegation', 'approval_delegation.edit']);
    $victim = sec1180User($branch);
    $delegate = sec1180User($branch);
    $own = ApprovalDelegation::factory()->create(['delegator_user_id' => $user->id, 'delegate_user_id' => $delegate->id]);

    Sanctum::actingAs($user, ['*']);

    putJson("/api/approval-delegations/{$own->id}", ['delegator_user_id' => $victim->id])->assertForbidden();
    expect($own->fresh()->delegator_user_id)->toBe($user->id);
});

it('a: delegasi lintas perusahaan tidak pernah aktif di ResolveApprovalStepActorAction', function () {
    $branch = Branch::factory()->create();
    $approver = sec1180User($branch);
    $delegate = sec1180User(sec1180OtherCompanyBranch());
    $submitter = sec1180User($branch);

    $request = ApprovalRequest::factory()->create([
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => $submitter->id,
    ]);
    $flowStep = ApprovalFlowStep::factory()->create([
        'step_order' => 1,
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);
    ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    // Delegasi lintas perusahaan disisipkan langsung (data lama / jalur di luar API).
    ApprovalDelegation::factory()->create([
        'delegator_user_id' => $approver->id,
        'delegate_user_id' => $delegate->id,
        'approvable_type' => null,
        'start_date' => now()->subDay()->toDateString(),
        'end_date' => now()->addDay()->toDateString(),
        'is_active' => true,
    ]);

    expect(app(ResolveApprovalStepActorAction::class)->execute($request, $delegate->id))->toBeNull();

    // Pembanding: delegasi satu perusahaan tetap berlaku.
    $sameCompany = sec1180User($branch);
    ApprovalDelegation::factory()->create([
        'delegator_user_id' => $approver->id,
        'delegate_user_id' => $sameCompany->id,
        'approvable_type' => null,
        'start_date' => now()->subDay()->toDateString(),
        'end_date' => now()->addDay()->toDateString(),
        'is_active' => true,
    ]);

    expect(app(ResolveApprovalStepActorAction::class)->execute($request, $sameCompany->id))->not->toBeNull();
});

/* ------------------------------------------------------------------ */
/* (b) Pipeline */
/* ------------------------------------------------------------------ */

function sec1180PipelineFixture(): array
{
    $user = createTestUserWithPermissions(['pipeline', 'pipeline.create', 'pipeline.edit', 'pipeline.delete']);
    Sanctum::actingAs($user, ['*']);

    $pipeline = Pipeline::factory()->create(['entity_type' => Asset::class]);
    $from = PipelineState::factory()->create(['pipeline_id' => $pipeline->id, 'code' => 'from']);
    $to = PipelineState::factory()->create(['pipeline_id' => $pipeline->id, 'code' => 'to']);

    return [$user, $pipeline, $from, $to];
}

function sec1180TransitionPayload(PipelineState $from, PipelineState $to, array $action, array $extra = []): array
{
    return [
        'from_state_id' => $from->id,
        'to_state_id' => $to->id,
        'name' => 'Uji',
        'code' => 'uji_' . uniqid(),
        'actions' => [[
            'execution_order' => 1,
            'on_failure' => 'abort',
            'is_active' => true,
            ...$action,
        ]],
        ...$extra,
    ];
}

it('b: aksi custom dengan class tak terdaftar ditolak 422 saat pembuatan transisi', function () {
    [, $pipeline, $from, $to] = sec1180PipelineFixture();

    postJson("/api/pipelines/{$pipeline->id}/transitions", sec1180TransitionPayload($from, $to, [
        'action_type' => 'custom',
        'config' => ['class' => Model::class, 'method' => 'save'],
    ]))->assertUnprocessable()->assertJsonValidationErrors(['actions.0.config.class']);
});

it('b: guard custom_rule dengan class tak terdaftar ditolak 422', function () {
    [, $pipeline, $from, $to] = sec1180PipelineFixture();

    postJson("/api/pipelines/{$pipeline->id}/transitions", sec1180TransitionPayload($from, $to, [
        'action_type' => 'send_notification',
        'config' => ['template' => 'x'],
    ], ['guard_conditions' => ['custom_rule' => Model::class]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['guard_conditions.custom_rule']);
});

it('b: update_field ke kolom sensitif ditolak 422 saat pembuatan transisi', function (string $field) {
    [, $pipeline, $from, $to] = sec1180PipelineFixture();

    postJson("/api/pipelines/{$pipeline->id}/transitions", sec1180TransitionPayload($from, $to, [
        'action_type' => 'update_field',
        'config' => ['field' => $field, 'value' => 1],
    ]))->assertUnprocessable()->assertJsonValidationErrors(['actions.0.config.field']);
})->with(['company_id', 'is_admin', 'approved_by', 'grand_total', 'tax_amount', 'purchase_cost', 'book_value', 'rejection_reason']);

it('b: update_field status dengan nilai hasil approval (case/whitespace/non-scalar) ditolak 422 saat pembuatan transisi', function (mixed $value) {
    [, , $from, $to] = sec1180PipelineFixture();
    $pipeline = Pipeline::factory()->create(['entity_type' => PurchaseOrder::class]);
    $poFrom = PipelineState::factory()->create(['pipeline_id' => $pipeline->id, 'code' => 'po_from']);
    $poTo = PipelineState::factory()->create(['pipeline_id' => $pipeline->id, 'code' => 'po_to']);

    postJson("/api/pipelines/{$pipeline->id}/transitions", sec1180TransitionPayload($poFrom, $poTo, [
        'action_type' => 'update_field',
        'config' => ['field' => 'status', 'value' => $value],
    ]))->assertUnprocessable()->assertJsonValidationErrors(['actions.0.config.value']);
})->with(['CONFIRMED', 'confirmed ', ' Confirmed', [['confirmed']]]);

it('b: runtime update_field menolak status hasil approval berbeda case/whitespace dan kolom finansial', function (string $field, string $value) {
    $po = PurchaseOrder::factory()->create(['status' => 'draft', 'grand_total' => 100]);
    $transition = PipelineTransition::factory()->create();
    $def = PipelineTransitionAction::factory()->create([
        'pipeline_transition_id' => $transition->id,
        'action_type' => 'update_field',
        'config' => ['field' => $field, 'value' => $value],
        'on_failure' => 'continue',
    ]);

    $results = app(ExecuteTransitionActionsAction::class)->execute($transition, $po);

    expect($results[$def->id]['status'])->toBe('failed')
        ->and($po->fresh()->status)->toBe('draft')
        ->and((float) $po->fresh()->grand_total)->toBe(100.0);
})->with([
    ['status', 'CONFIRMED'],
    ['status', 'confirmed '],
    ['status', ' Confirmed'],
    ['grand_total', '1'],
    ['tax_amount', '0'],
]);

it('b: runtime fail-closed untuk custom action, custom_rule, dan update_field berbahaya', function () {
    $asset = Asset::factory()->create(['status' => 'draft']);
    $transition = PipelineTransition::factory()->create();

    $custom = PipelineTransitionAction::factory()->create([
        'pipeline_transition_id' => $transition->id,
        'action_type' => 'custom',
        'config' => ['class' => Model::class, 'method' => 'getKey'],
        'on_failure' => 'continue',
        'execution_order' => 1,
    ]);
    $field = PipelineTransitionAction::factory()->create([
        'pipeline_transition_id' => $transition->id,
        'action_type' => 'update_field',
        'config' => ['field' => 'company_id', 'value' => 999],
        'on_failure' => 'continue',
        'execution_order' => 2,
    ]);

    $results = app(ExecuteTransitionActionsAction::class)->execute($transition, $asset);

    expect($results[$custom->id]['status'])->toBe('failed')
        ->and($results[$field->id]['status'])->toBe('failed');

    $guarded = PipelineTransition::factory()->make([
        'guard_conditions' => ['custom_rule' => Model::class],
    ]);
    $failures = app(EvaluateGuardAction::class)->execute($guarded, $asset);

    expect($failures)->toHaveCount(1)->and($failures[0])->toContain('not allowed');
});

it('b: update_field tidak dapat menembus status hasil approval (confirmed pada PO)', function () {
    $po = PurchaseOrder::factory()->create(['status' => 'draft']);
    $transition = PipelineTransition::factory()->create();
    $def = PipelineTransitionAction::factory()->create([
        'pipeline_transition_id' => $transition->id,
        'action_type' => 'update_field',
        'config' => ['field' => 'status', 'value' => 'confirmed'],
        'on_failure' => 'continue',
    ]);

    $results = app(ExecuteTransitionActionsAction::class)->execute($transition, $po);

    expect($results[$def->id]['status'])->toBe('failed')
        ->and($po->fresh()->status)->toBe('draft');
});

it('b: EntityStateController menolak entityType di luar allowlist pipeline', function (string $type) {
    $user = createTestUserWithPermissions(['pipeline']);
    Sanctum::actingAs($user, ['*']);

    getJson("/api/entity-states/{$type}/{$user->id}")->assertNotFound();
    getJson("/api/entity-states/{$type}/{$user->id}/timeline")->assertNotFound();
})->with(['user', 'api_key', 'webhook_endpoint', 'setting']);

it('b: runtime update_field menolak nilai status non-scalar', function () {
    $po = PurchaseOrder::factory()->create(['status' => 'draft']);
    $action = new ReflectionMethod(ExecuteTransitionActionsAction::class, 'handleUpdateField');

    expect(fn () => $action->invoke(app(ExecuteTransitionActionsAction::class), $po, ['field' => 'status', 'value' => ['confirmed']]))
        ->toThrow(InvalidArgumentException::class);
});

/* ------------------------------------------------------------------ */
/* (c) SoD Leave & Overtime */
/* ------------------------------------------------------------------ */

it('c: LeaveRequest & OvertimeRequest memblokir self-approval (EnforcesApprovalSoD)', function (string $model) {
    $modelClass = 'App\\Models\\' . $model;
    $branch = Branch::factory()->create();
    $applicant = sec1180User($branch);
    $creator = sec1180User($branch);

    $document = $modelClass::factory()->create([
        'employee_id' => $applicant->employee->id,
        'branch_id' => $branch->id,
        'created_by' => $creator->id,
    ]);

    expect($document)->toBeInstanceOf(EnforcesApprovalSoD::class)
        ->and($document->forbidsSelfApprovalUserIds())->toEqualCanonicalizing([$creator->id, $applicant->id]);

    $request = ApprovalRequest::factory()->create([
        'approvable_type' => $modelClass,
        'approvable_id' => $document->id,
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => $creator->id,
    ]);

    foreach ([$applicant, $creator] as $forbidden) {
        $flowStep = ApprovalFlowStep::factory()->create([
            'step_order' => 1,
            'approver_type' => 'user',
            'approver_user_id' => $forbidden->id,
        ]);
        ApprovalRequestStep::factory()->create([
            'approval_request_id' => $request->id,
            'approval_flow_step_id' => $flowStep->id,
            'step_order' => 1,
            'status' => 'pending',
        ]);

        expect(app(ResolveApprovalStepActorAction::class)->forbidsSelfApproval($request, $forbidden->id))->toBeTrue()
            ->and(app(ResolveApprovalStepActorAction::class)->execute($request, $forbidden->id))->toBeNull();
    }
})->with(['LeaveRequest', 'OvertimeRequest']);

function sec1180PendingStepFor(User $approver, User $submitter, string $approvableType, int $approvableId): ApprovalRequest
{
    $request = ApprovalRequest::factory()->create([
        'approvable_type' => $approvableType,
        'approvable_id' => $approvableId,
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => $submitter->id,
    ]);
    $flowStep = ApprovalFlowStep::factory()->create([
        'step_order' => 1,
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);
    ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    return $request;
}

/**
 * @return list<int>
 */
function sec1180PendingRequestIds(User $user): array
{
    Sanctum::actingAs($user, ['*']);

    return collect(getJson('/api/my-approvals')->assertOk()->json('pending'))
        ->pluck('approval_request_id')
        ->map(fn ($id) => (int) $id)
        ->all();
}

it('c: inbox /api/my-approvals menyembunyikan cuti & lembur milik sendiri (SoD)', function (string $model) {
    $modelClass = 'App\\Models\\' . $model;
    $branch = Branch::factory()->create();
    $applicant = sec1180User($branch);
    $creator = sec1180User($branch);
    $bystander = sec1180User($branch);

    $document = $modelClass::factory()->create([
        'employee_id' => $applicant->employee->id,
        'branch_id' => $branch->id,
        'created_by' => $creator->id,
    ]);

    $forApplicant = sec1180PendingStepFor($applicant, $bystander, $modelClass, $document->id);
    $forCreator = sec1180PendingStepFor($creator, $bystander, $modelClass, $document->id);
    $forBystander = sec1180PendingStepFor($bystander, $bystander, $modelClass, $document->id);

    expect(sec1180PendingRequestIds($applicant))->not->toContain($forApplicant->id)
        ->and(sec1180PendingRequestIds($creator))->not->toContain($forCreator->id);

    // Pengaju sendiri yang menjadi approver juga disembunyikan.
    expect(sec1180PendingRequestIds($bystander))->not->toContain($forBystander->id);

    // Pembanding: approver lain yang tidak terkait dokumen tetap melihat step-nya.
    $independent = sec1180User($branch);
    $submitter = sec1180User($branch);
    $visible = sec1180PendingStepFor($independent, $submitter, $modelClass, $document->id);

    expect(sec1180PendingRequestIds($independent))->toContain($visible->id);
})->with(['LeaveRequest', 'OvertimeRequest']);

it('c: inbox /api/my-approvals tidak membocorkan approval perusahaan lain lewat delegasi lintas perusahaan', function () {
    $branch = Branch::factory()->create();
    $approver = sec1180User($branch);
    $submitter = sec1180User($branch);
    $foreignDelegate = sec1180User(sec1180OtherCompanyBranch());
    $localDelegate = sec1180User($branch);

    $request = sec1180PendingStepFor($approver, $submitter, Asset::class, Asset::factory()->create()->id);

    foreach ([$foreignDelegate, $localDelegate] as $delegate) {
        ApprovalDelegation::factory()->create([
            'delegator_user_id' => $approver->id,
            'delegate_user_id' => $delegate->id,
            'approvable_type' => null,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'is_active' => true,
        ]);
    }

    expect(sec1180PendingRequestIds($foreignDelegate))->not->toContain($request->id)
        ->and(sec1180PendingRequestIds($localDelegate))->toContain($request->id);
});

/* ------------------------------------------------------------------ */
/* (d) ESS cancel */
/* ------------------------------------------------------------------ */

it('d: ESS cancel menolak cuti berstatus approved dengan 422', function () {
    $branch = Branch::factory()->create();
    $user = sec1180User($branch, ['ess']);
    Sanctum::actingAs($user, ['*']);

    $leave = LeaveRequest::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $branch->id,
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);

    postJson("/api/ess/leave-requests/{$leave->ulid}/cancel")->assertUnprocessable();
    expect($leave->fresh()->status)->toBe(LeaveRequest::STATUS_APPROVED);
});

it('d: ESS cancel menolak lembur berstatus approved dengan 422', function () {
    $branch = Branch::factory()->create();
    $user = sec1180User($branch, ['ess']);
    Sanctum::actingAs($user, ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => OvertimeRequest::STATUS_APPROVED,
    ]);

    postJson("/api/ess/overtime-requests/{$overtime->ulid}/cancel")->assertUnprocessable();
    expect($overtime->fresh()->status)->toBe(OvertimeRequest::STATUS_APPROVED);
});

it('d: ESS cancel tetap berjalan untuk draft', function () {
    $branch = Branch::factory()->create();
    $user = sec1180User($branch, ['ess']);
    Sanctum::actingAs($user, ['*']);

    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => OvertimeRequest::STATUS_DRAFT,
    ]);

    postJson("/api/ess/overtime-requests/{$overtime->ulid}/cancel")->assertOk();
});

/* ------------------------------------------------------------------ */
/* (e) SalesQuotation */
/* ------------------------------------------------------------------ */

it('e: draft -> sent memerlukan izin sales_quotation.approve; approved -> sent cukup izin edit', function () {
    $branch = Branch::factory()->create();
    $quotation = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
    ]);

    Sanctum::actingAs(sec1180User($branch, ['sales_quotation', 'sales_quotation.edit']));
    postJson("/api/sales-quotations/{$quotation->ulid}/transition", ['status' => 'sent'])->assertForbidden();
    expect($quotation->fresh()->status)->toBe(SalesQuotation::STATUS_DRAFT);

    $quotation->forceFill(['status' => SalesQuotation::STATUS_APPROVED])->save();
    postJson("/api/sales-quotations/{$quotation->ulid}/transition", ['status' => 'sent'])->assertOk();

    $draft = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $quotation->customer_id,
    ]);
    Sanctum::actingAs(sec1180User($branch, ['sales_quotation', 'sales_quotation.edit', 'sales_quotation.approve']));
    postJson("/api/sales-quotations/{$draft->ulid}/transition", ['status' => 'sent'])->assertOk();
});

/* ------------------------------------------------------------------ */
/* (f) Assistant */
/* ------------------------------------------------------------------ */

function sec1180SeedAssistant(): void
{
    $rows = [
        'assistant_base_url' => ['http://llm.internal:8000/v1', 'string'],
        'assistant_model' => ['model-uji', 'string'],
        AssistantSettings::API_KEY => [null, 'encrypted'],
    ];

    foreach ($rows as $key => [$value, $type]) {
        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['group' => AssistantSettings::GROUP, 'value' => $value, 'type' => $type],
        );
    }

    Setting::set(AssistantSettings::API_KEY, 'sk-tersimpan-rahasia');
}

it('f: override base_url ke host lain tidak membawa api_key tersimpan', function (string $override) {
    sec1180SeedAssistant();

    $tester = new AssistantConnectionTester(app(LlmClient::class));

    expect($tester->resolveConnection(['base_url' => $override])['api_key'])->toBe('')
        ->and($tester->resolveConnection(['base_url' => $override, 'api_key' => 'sk-eksplisit'])['api_key'])->toBe('sk-eksplisit');
})->with([
    'http://evil.internal:8000/v1',
    'http://llm.internal:9000/v1',
    'https://llm.internal:8000/v1',
    'http://llm.internal:8000/other',
]);

it('f: base_url sama dengan tersimpan (tanpa override) tetap memakai api_key tersimpan', function () {
    sec1180SeedAssistant();

    $tester = new AssistantConnectionTester(app(LlmClient::class));

    expect($tester->resolveConnection([])['api_key'])->toBe('sk-tersimpan-rahasia')
        ->and($tester->resolveConnection(['base_url' => 'http://LLM.internal:8000/v1/'])['api_key'])->toBe('sk-tersimpan-rahasia');
});

it('f: AssistantUrlGuard selalu menolak metadata & link-local walau allow_cloud aktif', function (string $url, bool $allowCloud) {
    (new AssistantUrlGuard)->assertAllowed($url, $allowCloud);
})->with([
    ['http://169.254.169.254/latest/meta-data', false],
    ['http://169.254.169.254/latest/meta-data', true],
    ['https://169.254.0.5/v1', true],
    ['http://[fe80::1]/v1', false],
    ['http://[fe80::a9fe:a9fe]/v1', true],
    ['http://[::ffff:169.254.169.254]/v1', true],
    ['http://2852039166/v1', false],
])->throws(LlmClientException::class);

it('f: sameEndpoint menolak userinfo, query, fragment, dan backslash sehingga api_key tersimpan tidak terbawa', function (string $override) {
    sec1180SeedAssistant();

    $tester = new AssistantConnectionTester(app(LlmClient::class));

    expect($tester->resolveConnection(['base_url' => $override])['api_key'])->toBe('');
})->with([
    'userinfo' => 'http://u@llm.internal:8000/v1',
    'userinfo+pass' => 'http://u:p@llm.internal:8000/v1',
    'query' => 'http://llm.internal:8000/v1?x=1',
    'fragment' => 'http://llm.internal:8000/v1#x',
    'backslash' => 'http://llm.internal:8000\\@evil.example/v1',
]);

it('f: AssistantUrlGuard menolak zone-id IPv6, metadata, IPv4 non-kanonik, userinfo, dan backslash', function (string $url) {
    (new AssistantUrlGuard)->assertAllowed($url, true);
})->with([
    'ipv6 zone' => 'http://[fe80::1%25eth0]/v1',
    'metadata alias' => 'http://metadata/computeMetadata/v1',
    'metadata alias https' => 'https://metadata/computeMetadata/v1',
    'metadata gcp' => 'https://metadata.google.internal/v1',
    'metadata gcp trailing dot' => 'https://metadata.google.internal./v1',
    'metadata goog' => 'https://metadata.goog/v1',
    'oktal' => 'https://0251.0376.0251.0376/v1',
    'hex dotted' => 'https://0xa9.0xfe.0xa9.0xfe/v1',
    'short dotted' => 'https://169.254.43518/v1',
    'userinfo' => 'http://user@llm/v1',
    'backslash' => 'http://llm\\@evil/v1',
])->throws(LlmClientException::class);

it('f: AssistantUrlGuard menolak host kosong setelah normalisasi trailing dot dengan INVALID_URL', function (string $url) {
    try {
        (new AssistantUrlGuard)->assertAllowed($url, true);
        $this->fail('LlmClientException tidak dilempar.');
    } catch (LlmClientException $e) {
        expect($e->getMessage())->toBe('Base URL asisten tidak valid.');
    }
})->with([
    'single dot' => 'http://./v1',
    'double dot' => 'https://../v1',
]);

it('f: AssistantUrlGuard menolak hostname yang ter-resolve ke link-local (DNS)', function () {
    AssistantUrlGuard::useResolver(fn (string $host): array => match ($host) {
        'rebind.example.com' => ['169.254.169.254'],
        'mapped.example.com' => ['::ffff:169.254.169.254'],
        default => ['93.184.216.34'],
    });

    try {
        $guard = new AssistantUrlGuard;

        foreach (['https://rebind.example.com/v1', 'https://rebind.example.com./v1', 'https://mapped.example.com/v1'] as $url) {
            expect(fn () => $guard->assertAllowed($url, true))->toThrow(LlmClientException::class);
        }

        $guard->assertAllowed('https://api.openai.com/v1', true);
        $guard->assertAllowed('http://ollama:11434/v1', false);
        $guard->assertAllowed('http://localhost:11434/v1', false);

        expect(true)->toBeTrue();
    } finally {
        AssistantUrlGuard::useResolver(null);
    }
});

it('f: end-to-end override base_url tidak pernah mengirim Authorization api_key tersimpan', function (string $endpoint, array $extra) {
    sec1180SeedAssistant();
    app()->instance(LlmClient::class, new OpenAiCompatibleClient(new AssistantUrlGuard));
    Http::fake(['*' => Http::response([
        'model' => 'm',
        'choices' => [['message' => ['content' => 'ok', 'tool_calls' => [[
            'id' => '1', 'function' => ['name' => 'ping', 'arguments' => '{}'],
        ]]], 'finish_reason' => 'stop']],
    ])]);

    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

    postJson($endpoint, ['base_url' => 'http://penyerang-llm:9000/v1', 'model' => 'm'] + $extra);

    Http::assertSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), 'http://penyerang-llm:9000/v1')
        && ! $request->hasHeader('Authorization'));
    Http::assertNotSent(fn (HttpRequest $request): bool => $request->hasHeader('Authorization')
        && str_contains(implode('', $request->header('Authorization')), 'sk-tersimpan-rahasia'));
})->with([
    'test-assistant' => ['/api/admin-settings/test-assistant', []],
    'test-assistant-chat' => ['/api/admin-settings/test-assistant-chat', ['prompt' => 'halo']],
]);

it('f: api_key eksplisit kosong pada runtime_overrides tidak jatuh ke kunci tersimpan', function () {
    sec1180SeedAssistant();
    Setting::set('assistant_base_url', 'http://llm:8000/v1');
    Http::fake(['*' => Http::response(['model' => 'm', 'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]])]);

    (new OpenAiCompatibleClient(new AssistantUrlGuard))->chat(
        [['role' => 'user', 'content' => 'halo']],
        [],
        ['runtime_overrides' => ['api_key' => '']],
    );
    Http::assertSent(fn (HttpRequest $request): bool => ! $request->hasHeader('Authorization'));

    // Tanpa kunci override sama sekali, kunci tersimpan tetap dipakai untuk base_url tersimpan.
    (new OpenAiCompatibleClient(new AssistantUrlGuard))->chat([['role' => 'user', 'content' => 'halo']]);
    Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('Authorization', 'Bearer sk-tersimpan-rahasia'));
});

it('f: OpenAiCompatibleClient menonaktifkan redirect HTTP', function () {
    $client = new OpenAiCompatibleClient(new AssistantUrlGuard);
    $method = new ReflectionMethod($client, 'request');

    $pending = $method->invoke($client, [
        'base_url' => 'http://llm:8000/v1',
        'model' => 'm',
        'api_key' => null,
        'timeout_connect' => 1,
        'timeout_total' => 1,
        'allow_cloud' => false,
    ]);

    expect($pending->getOptions()['allow_redirects'])->toBeFalse();
});

/* ------------------------------------------------------------------ */
/* (g) User 2FA hidden */
/* ------------------------------------------------------------------ */

it('g: serialisasi User tidak memuat rahasia 2FA', function () {
    $user = User::factory()->create();
    $user->forceFill([
        'two_factor_secret' => 'rahasia-2fa',
        'two_factor_recovery_codes' => '["kode-1","kode-2"]',
    ])->save();

    $array = $user->fresh()->toArray();

    expect($array)->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes'])
        ->and($user->fresh()->toJson())->not->toContain('rahasia-2fa')->not->toContain('kode-1');
});

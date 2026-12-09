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
})->with(['company_id', 'is_admin', 'approved_by', 'grand_total']);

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

<?php

use App\Models\ApprovalDelegation;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Asset;
use App\Models\Company;
use App\Models\Employment;
use App\Models\Pipeline;
use App\Models\PipelineState;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ulid');

/**
 * @param  array<string>  $permissions
 */
function workflowApprovalUlidActor(array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * @param  array<string>  $permissions
 */
function workflowApprovalUlidCompanyUser(int $companyId, array $permissions = []): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $companyId,
        'branch_id' => null,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

/**
 * @return array{0: ApprovalRequest, 1: ApprovalRequestStep}
 */
function workflowApprovalUlidPendingRequest(User $approver): array
{
    $request = ApprovalRequest::factory()->create([
        'status' => 'pending',
        'current_step_order' => 1,
    ]);

    $flowStep = ApprovalFlowStep::factory()->create([
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);

    $step = ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    return [$request, $step];
}

/**
 * @return array<string, array{0: class-string, 1: string}>
 */
function workflowApprovalUlidCases(): array
{
    return [
        'approval-flows' => [ApprovalFlow::class, 'approval_flows'],
        'approval-delegations' => [ApprovalDelegation::class, 'approval_delegations'],
        'approval-requests' => [ApprovalRequest::class, 'approval_requests'],
        'pipelines' => [Pipeline::class, 'pipelines'],
    ];
}

foreach (workflowApprovalUlidCases() as $label => [$model, $table]) {
    test("kolom ulid {$label} NOT NULL + UNIQUE dan terisi 26 karakter lowercase", function () use ($model, $table) {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeFalse()
            ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

        $record = $model::factory()->create();

        expect($record->ulid)->toBeString()->toHaveLength(26)
            ->and($record->ulid)->toBe(strtolower($record->ulid))
            ->and((new $model)->getRouteKeyName())->toBe('ulid');
    });
}

test('approval flow: show dan update memakai ulid dan JSON memuat id + ulid', function () {
    workflowApprovalUlidActor(['approval_flow', 'approval_flow.edit']);
    $flow = ApprovalFlow::factory()->create();

    getJson("/api/approval-flows/{$flow->ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $flow->id)
        ->assertJsonPath('data.ulid', $flow->ulid);

    putJson("/api/approval-flows/{$flow->ulid}", [
        'name' => 'Updated Approval Flow',
        'code' => $flow->code,
    ])
        ->assertOk()
        ->assertJsonPath('data.ulid', $flow->ulid)
        ->assertJsonPath('data.code', $flow->code);
});

test('approval flow: fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () {
    workflowApprovalUlidActor(['approval_flow', 'approval_flow.edit', 'approval_flow.delete']);
    $flow = ApprovalFlow::factory()->create();

    config(['ulid.numeric_route_fallback' => false]);

    getJson("/api/approval-flows/{$flow->id}")->assertNotFound();
    putJson("/api/approval-flows/{$flow->id}", ['name' => 'Blocked'])->assertNotFound();
    deleteJson("/api/approval-flows/{$flow->id}")->assertNotFound();

    getJson("/api/approval-flows/{$flow->ulid}")->assertOk();
});

test('approval flow: fallback numerik aktif tetap melayani id numerik selama transisi', function () {
    workflowApprovalUlidActor(['approval_flow']);
    config(['ulid.numeric_route_fallback' => true]);
    $flow = ApprovalFlow::factory()->create();

    getJson("/api/approval-flows/{$flow->id}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $flow->ulid);
});

test('approval delegation: show menerima ulid dan JSON memuat id + ulid', function () {
    $user = workflowApprovalUlidActor([
        'approval_delegation',
        'approval_delegation.manage_all',
    ]);
    $delegation = ApprovalDelegation::factory()->create([
        'delegator_user_id' => $user->id,
        'delegate_user_id' => User::factory()->create()->id,
    ]);

    getJson("/api/approval-delegations/{$delegation->ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $delegation->id)
        ->assertJsonPath('data.ulid', $delegation->ulid);
});

test('approval delegation: fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () {
    $user = workflowApprovalUlidActor([
        'approval_delegation',
        'approval_delegation.manage_all',
        'approval_delegation.delete',
    ]);
    $delegation = ApprovalDelegation::factory()->create([
        'delegator_user_id' => $user->id,
        'delegate_user_id' => User::factory()->create()->id,
    ]);

    config(['ulid.numeric_route_fallback' => false]);

    getJson("/api/approval-delegations/{$delegation->id}")->assertNotFound();
    deleteJson("/api/approval-delegations/{$delegation->id}")->assertNotFound();

    getJson("/api/approval-delegations/{$delegation->ulid}")->assertOk();
});

test('approval delegation: delegasi perusahaan lain tidak dapat diakses lintas perusahaan', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $actorA = workflowApprovalUlidCompanyUser($companyA->id, [
        'approval_delegation',
        'approval_delegation.delete',
        'approval_delegation.manage_all',
    ]);
    $delegatorB = workflowApprovalUlidCompanyUser($companyB->id);
    $delegateB = workflowApprovalUlidCompanyUser($companyB->id);

    $delegation = ApprovalDelegation::factory()->create([
        'delegator_user_id' => $delegatorB->id,
        'delegate_user_id' => $delegateB->id,
    ]);

    Sanctum::actingAs($actorA, ['*']);

    getJson("/api/approval-delegations/{$delegation->ulid}")->assertNotFound();
    deleteJson("/api/approval-delegations/{$delegation->ulid}")->assertNotFound();
});

test('approval request: inbox memuat ulid dan approve menerima ulid', function () {
    $approver = User::factory()->create();
    [$request, $step] = workflowApprovalUlidPendingRequest($approver);

    Sanctum::actingAs($approver, ['*']);

    $inbox = getJson('/api/my-approvals')->assertOk();
    $ulids = collect($inbox->json('pending'))->pluck('request.ulid');

    expect($ulids)->toContain($request->ulid);

    postJson("/api/my-approvals/{$request->ulid}/approve", ['comments' => 'Disetujui'])
        ->assertOk();

    expect($step->fresh()->status)->toBe('approved');
});

test('approval request: fallback numerik nonaktif menolak id numerik 404 sedangkan ulid berfungsi', function () {
    $approver = User::factory()->create();
    [$request, $step] = workflowApprovalUlidPendingRequest($approver);

    Sanctum::actingAs($approver, ['*']);
    config(['ulid.numeric_route_fallback' => false]);

    postJson("/api/my-approvals/{$request->id}/approve", ['comments' => 'Blocked'])
        ->assertNotFound();

    expect($step->fresh()->status)->toBe('pending');

    postJson("/api/my-approvals/{$request->ulid}/approve", ['comments' => 'Disetujui'])
        ->assertOk();

    expect($step->fresh()->status)->toBe('approved');
});

test('approval request: approver lain tidak melihat permintaan lintas pengguna/perusahaan', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $actorA = workflowApprovalUlidCompanyUser($companyA->id);
    $approverB = workflowApprovalUlidCompanyUser($companyB->id);

    [$request] = workflowApprovalUlidPendingRequest($approverB);

    Sanctum::actingAs($actorA, ['*']);

    $response = getJson('/api/my-approvals')->assertOk();

    expect(collect($response->json('pending'))->pluck('request.id')->all())
        ->not->toContain($request->id)
        ->and($response->getContent())->not->toContain($request->ulid);
});

test('pipeline: show, update, dan sub-resource states menerima ulid', function () {
    workflowApprovalUlidActor(['pipeline', 'pipeline.edit']);
    $pipeline = Pipeline::factory()->create();
    PipelineState::factory()->create([
        'pipeline_id' => $pipeline->id,
        'code' => 'draft',
        'name' => 'Draft',
        'type' => 'initial',
    ]);

    getJson("/api/pipelines/{$pipeline->ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $pipeline->id)
        ->assertJsonPath('data.ulid', $pipeline->ulid);

    putJson("/api/pipelines/{$pipeline->ulid}", ['name' => 'Updated Pipeline'])
        ->assertOk()
        ->assertJsonPath('data.ulid', $pipeline->ulid)
        ->assertJsonPath('data.name', 'Updated Pipeline');

    getJson("/api/pipelines/{$pipeline->ulid}/states")->assertOk();
});

test('pipeline: fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () {
    workflowApprovalUlidActor(['pipeline', 'pipeline.edit', 'pipeline.delete']);
    $pipeline = Pipeline::factory()->create();

    config(['ulid.numeric_route_fallback' => false]);

    getJson("/api/pipelines/{$pipeline->id}")->assertNotFound();
    getJson("/api/pipelines/{$pipeline->id}/states")->assertNotFound();
    putJson("/api/pipelines/{$pipeline->id}", ['name' => 'Blocked'])->assertNotFound();
    deleteJson("/api/pipelines/{$pipeline->id}")->assertNotFound();

    getJson("/api/pipelines/{$pipeline->ulid}")->assertOk();
    getJson("/api/pipelines/{$pipeline->ulid}/states")->assertOk();
});

test('pipeline: fallback numerik aktif tetap melayani id numerik selama transisi', function () {
    workflowApprovalUlidActor(['pipeline']);
    config(['ulid.numeric_route_fallback' => true]);
    $pipeline = Pipeline::factory()->create();

    getJson("/api/pipelines/{$pipeline->id}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $pipeline->ulid);
});

test('entity state: fallback numerik nonaktif menolak id numerik 404 dan ulid tetap berfungsi', function () {
    workflowApprovalUlidActor(['pipeline']);

    $pipeline = Pipeline::factory()->create([
        'entity_type' => Asset::class,
        'is_active' => true,
    ]);
    PipelineState::factory()->create([
        'pipeline_id' => $pipeline->id,
        'code' => 'draft',
        'name' => 'Draft',
        'type' => 'initial',
    ]);

    $asset = Asset::factory()->create();

    config(['ulid.numeric_route_fallback' => false]);

    getJson("/api/entity-states/asset/{$asset->id}")->assertNotFound();
    getJson("/api/entity-states/asset/{$asset->id}/timeline")->assertNotFound();

    getJson("/api/entity-states/asset/{$asset->ulid}")
        ->assertSuccessful()
        ->assertJsonPath('data.entity_id', $asset->id);
});

test('entity state: fallback numerik aktif tetap melayani id numerik selama transisi', function () {
    workflowApprovalUlidActor(['pipeline']);

    $pipeline = Pipeline::factory()->create([
        'entity_type' => Asset::class,
        'is_active' => true,
    ]);
    PipelineState::factory()->create([
        'pipeline_id' => $pipeline->id,
        'code' => 'draft',
        'name' => 'Draft',
        'type' => 'initial',
    ]);

    $asset = Asset::factory()->create();

    config(['ulid.numeric_route_fallback' => true]);

    getJson("/api/entity-states/asset/{$asset->id}")
        ->assertSuccessful()
        ->assertJsonPath('data.entity_id', $asset->id);
});

test('migrasi 2027_01_02_000012 dapat di-down lalu up ulang secara idempoten', function () {
    $migration = require database_path('migrations/2027_01_02_000012_add_ulid_to_workflow_approval_tables.php');
    $tables = ['approval_flows', 'approval_delegations', 'approval_requests', 'pipelines'];

    $migration->down();

    foreach ($tables as $table) {
        expect(Schema::hasColumn($table, 'ulid'))->toBeFalse();
    }

    $migration->up();
    $migration->up();

    foreach ($tables as $table) {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeFalse()
            ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();
    }
});

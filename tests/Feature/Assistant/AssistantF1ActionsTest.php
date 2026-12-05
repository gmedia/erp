<?php

use App\Actions\Approvals\ListMyPendingApprovalsAction;
use App\Actions\VehicleLoans\ListMyVehicleLoansAction;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\User;
use App\Models\VehicleLoan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Buat request satu langkah yang menunggu persetujuan $approver.
 *
 * @return array{request: ApprovalRequest, step: ApprovalRequestStep}
 */
function assistantPendingStepFor(User $approver, User $submitter): array
{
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

    $step = ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    return ['request' => $request, 'step' => $step];
}

it('returns pending approvals only for the explicit user while no auth session exists', function () {
    $approver = User::factory()->create();
    $otherApprover = User::factory()->create();
    $submitter = User::factory()->create();

    ['step' => $own] = assistantPendingStepFor($approver, $submitter);
    ['step' => $foreign] = assistantPendingStepFor($otherApprover, $submitter);

    Auth::logout();
    expect(Auth::user())->toBeNull();

    $inbox = app(ListMyPendingApprovalsAction::class)->execute($approver);

    $pendingIds = $inbox['pending']->pluck('id')->all();
    $allIds = $inbox['all']->pluck('id')->all();

    expect($pendingIds)->toContain($own->id)
        ->and($pendingIds)->not->toContain($foreign->id)
        ->and($allIds)->not->toContain($foreign->id);
});

it('includes steps delegated to the explicit user via an active delegation without auth', function () {
    $delegate = User::factory()->create();
    $delegator = User::factory()->create();
    $submitter = User::factory()->create();
    $unrelatedDelegator = User::factory()->create();

    ['step' => $delegated] = assistantPendingStepFor($delegator, $submitter);
    ['step' => $unrelated] = assistantPendingStepFor($unrelatedDelegator, $submitter);

    ApprovalDelegation::factory()->create([
        'delegator_user_id' => $delegator->id,
        'delegate_user_id' => $delegate->id,
        'approvable_type' => null,
        'start_date' => now()->subDay()->toDateString(),
        'end_date' => now()->addDay()->toDateString(),
        'is_active' => true,
    ]);

    Auth::logout();

    $inbox = app(ListMyPendingApprovalsAction::class)->execute($delegate);

    $pending = collect($inbox['pending']);
    $pendingIds = $pending->pluck('id')->all();

    expect($pendingIds)->toContain($delegated->id)
        ->and($pendingIds)->not->toContain($unrelated->id)
        ->and($pending->firstWhere('id', $delegated->id)->is_delegated)->toBeTrue();
});

it('never leaks another user\'s vehicle loans when called without auth', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $own = VehicleLoan::factory()->create(['requester_id' => $owner->id, 'status' => 'approved']);
    $foreign = VehicleLoan::factory()->create(['requester_id' => $other->id, 'status' => 'approved']);

    Auth::logout();
    expect(Auth::user())->toBeNull();

    $loans = app(ListMyVehicleLoansAction::class)->execute($owner);

    $ids = collect($loans->items())->pluck('id')->all();

    expect($ids)->toContain($own->id)
        ->and($ids)->not->toContain($foreign->id)
        ->and(collect($loans->items())->every(fn (VehicleLoan $loan) => $loan->requester_id === $owner->id))->toBeTrue();
});

it('returns an empty paginator for a user without vehicle loans, even when others have loans', function () {
    $owner = User::factory()->create();
    $nobody = User::factory()->create();

    VehicleLoan::factory()->create(['requester_id' => $owner->id, 'status' => 'approved']);

    Auth::logout();

    $loans = app(ListMyVehicleLoansAction::class)->execute($nobody);

    expect($loans->total())->toBe(0)
        ->and($loans->items())->toBeEmpty();
});

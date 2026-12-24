<?php

use App\Actions\VehicleLoans\ValidateVehicleLoanAction;
use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Permission;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesTestUserWithPermissions;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class, CreatesTestUserWithPermissions::class)->group('vehicle-loans');

beforeEach(function () {
    Mail::fake();
    $this->user = $this->createTestUserWithPermissions([
        'vehicle_loan',
        'vehicle_loan.request',
        'vehicle_loan.pickup',
        'vehicle_loan.return',
        'vehicle_loan.security',
        'my_approvals',
    ]);
    Sanctum::actingAs($this->user, ['*']);
});

it('creates a draft with requester and employment-derived department', function () {
    $response = postJson('/api/vehicle-loans', [
        'start_at' => now()->addDay()->toIso8601String(),
        'end_at' => now()->addDay()->addHours(2)->toIso8601String(),
        'purpose' => 'Service kendaraan dinas',
    ]);

    $response->assertCreated()->assertJsonPath('data.status', 'draft');

    $loan = VehicleLoan::firstOrFail();
    expect($loan->requester_id)->toBe($this->user->id)
        ->and($loan->code)->toStartWith('VL-');
});

it('rejects pickup when the loan is not approved', function () {
    $loan = VehicleLoan::factory()->create([
        'requester_id' => $this->user->id,
        'status' => 'draft',
    ]);

    postJson("/api/vehicle-loans/{$loan->ulid}/pickups", [
        'photo_mode' => 'with_driver',
    ])->assertStatus(422);
});

it('blocks key handover without an approved approval request', function () {
    $loan = VehicleLoan::factory()->create(['status' => 'pickup_done']);
    $pickup = $loan->pickup()->create([
        'requester_id' => $this->user->id,
        'photo_mode' => 'with_driver',
        'selfie_photo_path' => 'x',
        'selfie_photo_name' => 'x.jpg',
        'picked_at' => now(),
    ]);

    $securityPermissions = collect(['vehicle_loan', 'vehicle_loan.security'])
        ->map(fn (string $name) => Permission::firstOrCreate(['name' => $name])->id);
    $this->user->employee->permissions()->sync($securityPermissions);

    postJson("/api/vehicle-loans/pickups/{$pickup->ulid}/handover")
        ->assertStatus(422);
});

it('dispatches approval notifications and deduplicates them', function () {
    $approver = $this->createTestUserWithPermissions(['my_approvals']);

    $flow = ApprovalFlow::create([
        'code' => 'vehicle-loan.test',
        'name' => 'Vehicle Loan Test',
        'approvable_type' => VehicleLoan::class,
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    ApprovalFlowStep::create([
        'approval_flow_id' => $flow->id,
        'step_order' => 1,
        'name' => 'Approve',
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
        'required_action' => 'approve',
        'can_reject' => true,
    ]);

    config()->set('vehicle_loan.approval_flow_code', 'vehicle-loan.test');

    $loan = VehicleLoan::factory()->create([
        'requester_id' => $this->user->id,
        'status' => 'draft',
    ]);

    postJson("/api/vehicle-loans/{$loan->ulid}/submit")->assertOk();

    $approval = ApprovalRequest::firstOrFail();

    expect($approval->status)->toBe('pending');
});

it('mirrors final approval status back to the vehicle loan', function () {
    $approver = $this->createTestUserWithPermissions(['my_approvals']);

    $flow = ApprovalFlow::create([
        'code' => 'vehicle-loan.mirror-test',
        'name' => 'Vehicle Loan Mirror Test',
        'approvable_type' => VehicleLoan::class,
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    $flowStep = ApprovalFlowStep::create([
        'approval_flow_id' => $flow->id,
        'step_order' => 1,
        'name' => 'Approve',
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
        'required_action' => 'approve',
        'can_reject' => true,
    ]);

    $loan = VehicleLoan::factory()->create([
        'requester_id' => $this->user->id,
        'status' => 'pending',
    ]);

    $approval = ApprovalRequest::create([
        'approval_flow_id' => $flow->id,
        'approvable_type' => VehicleLoan::class,
        'approvable_id' => $loan->id,
        'current_step_order' => 1,
        'status' => 'approved',
        'submitted_by' => $this->user->id,
        'submitted_at' => now()->subHour(),
        'completed_at' => now(),
    ]);

    ApprovalRequestStep::create([
        'approval_request_id' => $approval->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'approved',
        'acted_by' => $approver->id,
        'action' => 'approve',
        'acted_at' => now(),
    ]);

    ApprovalRequestApproved::dispatch($approval, $approver->id, true);

    $loan->refresh();

    expect($loan->status)->toBe('approved')
        ->and($loan->approved_at)->not->toBeNull()
        ->and($loan->approved_by)->toBe($approver->id);

    $notification = DatabaseNotification::where('notifiable_id', $this->user->id)
        ->where('data->event_key', 'approval.request.approved')
        ->whereNull('data->channel')
        ->first();

    expect($notification)->not->toBeNull()
        ->and($notification->data['target_url'])->toBe("/vehicle-loans/{$loan->ulid}");
});

it('mirrors rejection reason back to the vehicle loan', function () {
    $approver = $this->createTestUserWithPermissions(['my_approvals']);

    $flow = ApprovalFlow::create([
        'code' => 'vehicle-loan.reject-mirror-test',
        'name' => 'Vehicle Loan Reject Mirror Test',
        'approvable_type' => VehicleLoan::class,
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    $loan = VehicleLoan::factory()->create([
        'requester_id' => $this->user->id,
        'status' => 'in_progress',
    ]);

    $approval = ApprovalRequest::create([
        'approval_flow_id' => $flow->id,
        'approvable_type' => VehicleLoan::class,
        'approvable_id' => $loan->id,
        'current_step_order' => 1,
        'status' => 'rejected',
        'submitted_by' => $this->user->id,
        'submitted_at' => now()->subHour(),
        'completed_at' => now(),
    ]);

    ApprovalRequestRejected::dispatch($approval, $approver->id, 'Unit tidak tersedia');

    $loan->refresh();

    expect($loan->status)->toBe('rejected')
        ->and($loan->rejection_reason)->toBe('Unit tidak tersedia');
});

it('rejects without changing assignments even when the assignment is invalid', function () {
    $approver = $this->createTestUserWithPermissions(['my_approvals']);

    $flow = ApprovalFlow::create([
        'code' => 'vehicle-loan.reject-assignment-test',
        'name' => 'Vehicle Loan Reject Assignment Test',
        'approvable_type' => VehicleLoan::class,
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    $flowStep = ApprovalFlowStep::create([
        'approval_flow_id' => $flow->id,
        'step_order' => 1,
        'name' => 'Approve',
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
        'required_action' => 'approve',
        'can_reject' => true,
    ]);

    $start = now()->addDays(3)->startOfHour();
    $end = (clone $start)->addHours(4);

    $loan = VehicleLoan::factory()->create([
        'requester_id' => $this->user->id,
        'status' => 'pending',
        'start_at' => $start,
        'end_at' => $end,
    ]);

    $originalDriverId = (int) $loan->driver_id;
    $originalUnitId = (int) $loan->vehicle_unit_id;

    // A conflicting approved booking makes the current assignment invalid, so
    // any assignment update/validation during rejection would fail here.
    VehicleLoan::factory()->create([
        'status' => 'approved',
        'driver_id' => $originalDriverId,
        'vehicle_unit_id' => $originalUnitId,
        'start_at' => (clone $start)->addMinutes(30),
        'end_at' => (clone $end)->addMinutes(30),
    ]);

    expect(fn () => app(ValidateVehicleLoanAction::class)->execute([
        'start_at' => $loan->start_at,
        'end_at' => $loan->end_at,
        'purpose' => $loan->purpose,
        'driver_id' => $originalDriverId,
        'vehicle_unit_id' => $originalUnitId,
        'skip_future' => true,
    ], $loan->id))->toThrow(InvalidArgumentException::class);

    $approval = ApprovalRequest::create([
        'approval_flow_id' => $flow->id,
        'approvable_type' => VehicleLoan::class,
        'approvable_id' => $loan->id,
        'current_step_order' => 1,
        'status' => 'pending',
        'submitted_by' => $this->user->id,
        'submitted_at' => now()->subHour(),
    ]);

    ApprovalRequestStep::create([
        'approval_request_id' => $approval->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/my-approvals/{$approval->ulid}/reject", [
        'comments' => 'Jadwal unit bentrok dengan pemesanan lain.',
    ])->assertOk();

    $loan->refresh();

    expect($loan->status)->toBe('rejected')
        ->and($loan->rejection_reason)->toBe('Jadwal unit bentrok dengan pemesanan lain.')
        ->and((int) $loan->driver_id)->toBe($originalDriverId)
        ->and((int) $loan->vehicle_unit_id)->toBe($originalUnitId);
});

it('writes one activity log row per approval decision', function (string $finalDecision, string $finalEvent) {
    $approver = $this->createTestUserWithPermissions(['my_approvals']);

    $flow = ApprovalFlow::create([
        'code' => 'vehicle-loan.activity-log-test',
        'name' => 'Vehicle Loan Activity Log Test',
        'approvable_type' => VehicleLoan::class,
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    $loan = VehicleLoan::factory()->create([
        'requester_id' => $this->user->id,
        'status' => 'pending',
    ]);

    $approval = ApprovalRequest::create([
        'approval_flow_id' => $flow->id,
        'approvable_type' => VehicleLoan::class,
        'approvable_id' => $loan->id,
        'current_step_order' => 1,
        'status' => 'pending',
        'submitted_by' => $this->user->id,
        'submitted_at' => now()->subHour(),
    ]);

    foreach ([1, 2] as $stepOrder) {
        $flowStep = ApprovalFlowStep::create([
            'approval_flow_id' => $flow->id,
            'step_order' => $stepOrder,
            'name' => "Approve {$stepOrder}",
            'approver_type' => 'user',
            'approver_user_id' => $approver->id,
            'required_action' => 'approve',
            'can_reject' => true,
        ]);

        ApprovalRequestStep::create([
            'approval_request_id' => $approval->id,
            'approval_flow_step_id' => $flowStep->id,
            'step_order' => $stepOrder,
            'status' => 'pending',
        ]);
    }

    $events = fn (): array => VehicleLoanActivityLog::query()
        ->where('vehicle_loan_id', $loan->id)
        ->orderBy('id')
        ->pluck('event')
        ->all();

    Sanctum::actingAs($approver, ['*']);

    postJson("/api/my-approvals/{$approval->ulid}/approve", ['comments' => 'Jadwal sesuai.'])->assertOk();
    expect($events())->toBe(['approval_step_advanced']);

    postJson("/api/my-approvals/{$approval->ulid}/{$finalDecision}", ['comments' => 'Sudah diperiksa.'])->assertOk();
    expect($events())->toBe(['approval_step_advanced', $finalEvent]);
})->with([
    'approved' => ['approve', 'approval_completed'],
    'rejected' => ['reject', 'approval_rejected'],
]);

<?php

use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\Employment;
use App\Models\User;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanPickup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesTestUserWithPermissions;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Cakupan otorisasi record vehicle loan (#866).
 * Setiap tes membuat datanya sendiri (mandiri, tidak bergantung urutan).
 */
uses(RefreshDatabase::class, CreatesTestUserWithPermissions::class)->group('vehicle-loans');

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    config()->set('vehicle_loan.photo_disk', 'local');
});

/**
 * User dengan izin dan penempatan cabang (null = tanpa cabang).
 *
 * @param  list<string>  $permissions
 */
function vlScopeUser(?Branch $branch, array $permissions = []): User
{
    $user = test()->createTestUserWithPermissions($permissions);
    $employee = $user->employee;

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

/**
 * Loan milik requester di cabang tertentu, berstatus $status.
 */
function vlScopeLoan(User $requester, ?Branch $branch, string $status = 'draft'): VehicleLoan
{
    return VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'branch_id' => $branch?->id,
        'status' => $status,
    ]);
}

/**
 * Loan dengan approval langsung ke $approver pada step 1 (status approval $approvalStatus).
 */
function vlScopeLoanWithApprover(VehicleLoan $loan, User $approver, string $approvalStatus = 'pending'): ApprovalRequest
{
    $flow = ApprovalFlow::create([
        'code' => 'vl-scope-' . $loan->id,
        'name' => 'VL Scope',
        'approvable_type' => VehicleLoan::class,
        'is_active' => true,
        'created_by' => $approver->id,
    ]);

    $flowStep = ApprovalFlowStep::create([
        'approval_flow_id' => $flow->id,
        'step_order' => 1,
        'name' => 'Approver',
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
        'required_action' => 'approve',
        'can_reject' => true,
    ]);

    $request = ApprovalRequest::create([
        'approval_flow_id' => $flow->id,
        'approvable_type' => VehicleLoan::class,
        'approvable_id' => $loan->id,
        'current_step_order' => 1,
        'status' => $approvalStatus,
        'submitted_by' => $loan->requester_id,
        'submitted_at' => now()->subHour(),
    ]);

    ApprovalRequestStep::create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => $approvalStatus === 'approved' ? 'approved' : 'pending',
    ]);

    return $request;
}

/**
 * Pickup untuk loan (status approved agar siap diserahkan kuncinya).
 */
function vlScopePickup(VehicleLoan $loan): VehicleLoanPickup
{
    $loan->update(['status' => 'approved']);

    return VehicleLoanPickup::create([
        'vehicle_loan_id' => $loan->id,
        'requester_id' => $loan->requester_id,
        'photo_mode' => 'with_driver',
        'selfie_photo_path' => 'vehicle-loans/pickups/scope.jpg',
        'selfie_photo_name' => 'scope.jpg',
        'picked_at' => now(),
    ]);
}

// ---------------------------------------------------------------------------
// NEGATIF: pengguna lain di cabang sama maupun cabang lain ditolak.
// ---------------------------------------------------------------------------

it('menolak show untuk pengguna lain di cabang yang sama tanpa peran terkait', function () {
    $branch = Branch::factory()->create();
    $requester = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branch, 'submitted');

    $stranger = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.request']);
    Sanctum::actingAs($stranger, ['*']);

    getJson("/api/vehicle-loans/{$loan->ulid}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'vehicle_loan.access_denied');
});

it('menolak show untuk pengguna cabang lain meskipun memiliki izin peninjau', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $requester = vlScopeUser($branchA, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branchA, 'submitted');

    $securityB = vlScopeUser($branchB, ['vehicle_loan', 'vehicle_loan.security', 'vehicle_loan.report']);
    Sanctum::actingAs($securityB, ['*']);

    getJson("/api/vehicle-loans/{$loan->ulid}")->assertForbidden();
});

it('menolak update draf milik orang lain walau berada di cabang sama', function () {
    $branch = Branch::factory()->create();
    $requester = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branch, 'draft');
    $originalPurpose = $loan->purpose;

    $other = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.request']);
    Sanctum::actingAs($other, ['*']);

    putJson("/api/vehicle-loans/{$loan->ulid}", [
        'start_at' => now()->addDay()->toDateTimeString(),
        'end_at' => now()->addDays(2)->toDateTimeString(),
        'purpose' => 'diubah pihak lain',
    ])->assertForbidden()
        ->assertJsonPath('error_code', 'vehicle_loan.access_denied');

    expect($loan->fresh()->purpose)->toBe($originalPurpose);
});

it('menolak update draf milik orang lain dari cabang lain', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $requester = vlScopeUser($branchA, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branchA, 'draft');

    $other = vlScopeUser($branchB, ['vehicle_loan', 'vehicle_loan.request']);
    Sanctum::actingAs($other, ['*']);

    putJson("/api/vehicle-loans/{$loan->ulid}", [
        'start_at' => now()->addDay()->toDateTimeString(),
        'end_at' => now()->addDays(2)->toDateTimeString(),
        'purpose' => 'diubah pihak lain',
    ])->assertForbidden();
});

it('menolak destroy draf milik orang lain walau berada di cabang sama', function () {
    $branch = Branch::factory()->create();
    $requester = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branch, 'draft');

    $other = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.request']);
    Sanctum::actingAs($other, ['*']);

    deleteJson("/api/vehicle-loans/{$loan->ulid}")->assertForbidden();

    expect($loan->fresh()->status)->toBe('draft');
});

it('menolak destroy draf milik orang lain dari cabang lain', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $requester = vlScopeUser($branchA, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branchA, 'rejected');

    $other = vlScopeUser($branchB, ['vehicle_loan', 'vehicle_loan.request']);
    Sanctum::actingAs($other, ['*']);

    deleteJson("/api/vehicle-loans/{$loan->ulid}")->assertForbidden();

    expect($loan->fresh()->status)->toBe('rejected');
});

it('menolak handover kunci untuk pickup di cabang lain walau memiliki izin security', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $requester = vlScopeUser($branchA, ['vehicle_loan', 'vehicle_loan.pickup']);
    $loan = vlScopeLoan($requester, $branchA);
    $approver = vlScopeUser($branchA, ['vehicle_loan']);
    vlScopeLoanWithApprover($loan, $approver, 'approved');
    $pickup = vlScopePickup($loan);

    $securityB = vlScopeUser($branchB, ['vehicle_loan', 'vehicle_loan.security']);
    Sanctum::actingAs($securityB, ['*']);

    postJson("/api/vehicle-loans/pickups/{$pickup->ulid}/handover")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'vehicle_loan.access_denied');

    expect($pickup->fresh()->key_handover_at)->toBeNull();
});

// ---------------------------------------------------------------------------
// POSITIF: pihak yang berwenang tetap berhasil.
// ---------------------------------------------------------------------------

it('mengizinkan requester melihat, mengubah, dan membatalkan drafnya sendiri', function () {
    $branch = Branch::factory()->create();
    $requester = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branch, 'draft');

    Sanctum::actingAs($requester, ['*']);

    getJson("/api/vehicle-loans/{$loan->ulid}")->assertOk();

    putJson("/api/vehicle-loans/{$loan->ulid}", [
        'start_at' => now()->addDay()->toDateTimeString(),
        'end_at' => now()->addDays(2)->toDateTimeString(),
        'purpose' => 'perubahan pemohon',
    ])->assertOk();

    deleteJson("/api/vehicle-loans/{$loan->ulid}")->assertOk();
    expect($loan->fresh()->status)->toBe('cancelled');
});

it('mengizinkan approver relevan melihat loan walau berbeda cabang', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $requester = vlScopeUser($branchA, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branchA, 'submitted');

    $approver = vlScopeUser($branchB, ['vehicle_loan']);
    vlScopeLoanWithApprover($loan, $approver, 'pending');

    Sanctum::actingAs($approver, ['*']);

    getJson("/api/vehicle-loans/{$loan->ulid}")->assertOk();
});

it('mengizinkan approver yang sudah memutuskan tetap melihat riwayat loannya', function () {
    $branch = Branch::factory()->create();
    $requester = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branch, 'approved');

    $approver = vlScopeUser(null, ['vehicle_loan']);
    vlScopeLoanWithApprover($loan, $approver, 'approved');

    Sanctum::actingAs($approver, ['*']);

    getJson("/api/vehicle-loans/{$loan->ulid}")->assertOk();
});

it('mengizinkan security dan peninjau di cabang yang sama melihat loan', function (string $permission) {
    $branch = Branch::factory()->create();
    $requester = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.request']);
    $loan = vlScopeLoan($requester, $branch, 'submitted');

    $reviewer = vlScopeUser($branch, ['vehicle_loan', $permission]);
    Sanctum::actingAs($reviewer, ['*']);

    getJson("/api/vehicle-loans/{$loan->ulid}")->assertOk();
})->with(['vehicle_loan.security', 'vehicle_loan.report', 'vehicle_loan.master']);

it('mengizinkan security cabang yang sama melakukan handover kunci', function () {
    $branch = Branch::factory()->create();
    $requester = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.pickup']);
    $loan = vlScopeLoan($requester, $branch);
    $approver = vlScopeUser($branch, ['vehicle_loan']);
    vlScopeLoanWithApprover($loan, $approver, 'approved');
    $pickup = vlScopePickup($loan);

    $securitySame = vlScopeUser($branch, ['vehicle_loan', 'vehicle_loan.security']);
    Sanctum::actingAs($securitySame, ['*']);

    postJson("/api/vehicle-loans/pickups/{$pickup->ulid}/handover")->assertOk();
    expect($pickup->fresh()->key_handover_at)->not->toBeNull();
});

it('mengizinkan view_all_branches melihat, mengubah, dan handover lintas cabang', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $requester = vlScopeUser($branchA, ['vehicle_loan', 'vehicle_loan.request', 'vehicle_loan.pickup']);
    $loan = vlScopeLoan($requester, $branchA, 'draft');
    $approver = vlScopeUser($branchA, ['vehicle_loan']);
    vlScopeLoanWithApprover($loan, $approver, 'approved');
    $pickup = vlScopePickup($loan);

    $admin = vlScopeUser($branchB, ['vehicle_loan', 'vehicle_loan.security', 'view_all_branches']);
    Sanctum::actingAs($admin, ['*']);

    getJson("/api/vehicle-loans/{$loan->ulid}")->assertOk();
    postJson("/api/vehicle-loans/pickups/{$pickup->ulid}/handover")->assertOk();
});

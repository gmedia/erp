<?php

use App\Exceptions\ApiErrorException;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\User;
use App\Models\VehicleLoan;
use App\Services\Assistant\Tools\MyPendingApprovalsTool;
use App\Services\Assistant\Tools\MyVehicleLoansTool;
use App\Services\Assistant\Tools\ToolInvocationResult;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Registry berisi kedua tool F1. Dibuat per test agar mandiri.
 */
function selfServiceRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(MyPendingApprovalsTool::class));
    $registry->register(app(MyVehicleLoansTool::class));

    return $registry;
}

/**
 * User dengan employee dan (opsional) izin vehicle_loan. Mandiri.
 */
function selfServiceUser(bool $withVehicleLoanPermission = true): User
{
    $user = User::factory()->create();
    Employee::factory()->create(['user_id' => $user->id]);

    if ($withVehicleLoanPermission) {
        $permission = Permission::firstOrCreate(
            ['name' => 'vehicle_loan'],
            ['display_name' => 'Vehicle Loan'],
        );
        $user->employee->permissions()->syncWithoutDetaching([$permission->id]);
    }

    return $user->fresh();
}

/**
 * Satu step persetujuan pending yang menunggu $approver. Mandiri.
 */
function selfServicePendingStep(User $approver, string $notes = 'Catatan biasa'): ApprovalRequestStep
{
    $request = ApprovalRequest::factory()->create([
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => User::factory()->create()->id,
        'submitted_at' => now(),
    ]);

    $flowStep = ApprovalFlowStep::factory()->create([
        'step_order' => 1,
        'name' => 'Persetujuan Manajer',
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);

    return ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
        'comments' => $notes,
    ]);
}

/**
 * Peminjaman kendaraan milik $requester. Mandiri.
 */
function selfServiceLoan(User $requester, array $attributes = []): VehicleLoan
{
    return VehicleLoan::factory()->create(array_merge([
        'requester_id' => $requester->id,
        'branch_id' => Branch::factory()->create()->id,
        'purpose' => 'Kunjungan lapangan',
    ], $attributes));
}

it('hides my_vehicle_loans from users without vehicle_loan permission and rejects invoke with 403', function () {
    $user = selfServiceUser(withVehicleLoanPermission: false);
    $registry = selfServiceRegistry();

    $names = collect($registry->toolsForUser($user))->pluck('function.name')->all();

    expect($names)->toContain('my_pending_approvals')
        ->and($names)->not->toContain('my_vehicle_loans');

    expect(fn () => $registry->invoke('my_vehicle_loans', $user, []))
        ->toThrow(ApiErrorException::class);
});

it('shows my_vehicle_loans to users with vehicle_loan permission', function () {
    $user = selfServiceUser(withVehicleLoanPermission: true);

    $names = collect(selfServiceRegistry()->toolsForUser($user))->pluck('function.name')->all();

    expect($names)->toContain('my_vehicle_loans');
});

it('isolates pending approvals to the owner', function () {
    $userA = selfServiceUser();
    $userB = selfServiceUser();

    $ownStep = selfServicePendingStep($userA);
    $foreignStep = selfServicePendingStep($userB);

    $result = selfServiceRegistry()->invoke('my_pending_approvals', $userA, []);
    $ids = collect($result->data['approvals'])->pluck('id')->all();

    expect($ids)->toContain($ownStep->id)
        ->and($ids)->not->toContain($foreignStep->id);
});

it('explains an empty approval list when the account has no employee record', function () {
    $user = User::factory()->create();

    $result = selfServiceRegistry()->invoke('my_pending_approvals', $user, []);

    expect($result->data['approvals'])->toBe([])
        ->and($result->data['employee_profile_status'])->toBe('not_linked')
        ->and($result->data['note'])->toContain('tidak terhubung ke profil karyawan')
        ->and($result->rowCount)->toBe(0);
});

it('keeps the plain response shape for an employee without pending approvals', function () {
    $result = selfServiceRegistry()->invoke('my_pending_approvals', selfServiceUser(), []);

    expect($result->data)->toBe(['approvals' => []]);
});

it('still returns approvals assigned directly to an account without an employee record', function () {
    $user = User::factory()->create();
    $step = selfServicePendingStep($user);

    $result = selfServiceRegistry()->invoke('my_pending_approvals', $user, []);

    expect(array_keys($result->data))->toBe(['approvals'])
        ->and(array_column($result->data['approvals'], 'id'))->toBe([$step->id]);
});

it('isolates vehicle loans to the owner', function () {
    $userA = selfServiceUser();
    $userB = selfServiceUser();

    $ownLoan = selfServiceLoan($userA, ['code' => 'VL-A-0001']);
    selfServiceLoan($userB, ['code' => 'VL-B-0001']);

    $result = selfServiceRegistry()->invoke('my_vehicle_loans', $userA, []);
    $codes = collect($result->data['loans'])->pluck('loan_code')->all();

    expect($codes)->toContain($ownLoan->code)
        ->and($codes)->not->toContain('VL-B-0001');
});

it('works without an authenticated session (queue worker simulation)', function () {
    $user = selfServiceUser();
    selfServicePendingStep($user);
    selfServiceLoan($user);

    Auth::logout();
    expect(Auth::user())->toBeNull();

    $registry = selfServiceRegistry();

    $approvals = $registry->invoke('my_pending_approvals', $user, []);
    $loans = $registry->invoke('my_vehicle_loans', $user, []);

    expect($approvals)->toBeInstanceOf(ToolInvocationResult::class)
        ->and($approvals->rowCount)->toBe(1)
        ->and($loans)->toBeInstanceOf(ToolInvocationResult::class)
        ->and($loans->rowCount)->toBe(1);
});

it('rejects foreign arguments with 422 for both tools', function () {
    $user = selfServiceUser();
    $registry = selfServiceRegistry();

    expect(fn () => $registry->invoke('my_pending_approvals', $user, ['owner_id' => 1]))
        ->toThrow(ValidationException::class);

    expect(fn () => $registry->invoke('my_vehicle_loans', $user, ['owner_id' => 1]))
        ->toThrow(ValidationException::class);
});

it('rejects out-of-range limit and unknown loan status with 422', function () {
    $user = selfServiceUser();
    $registry = selfServiceRegistry();

    expect(fn () => $registry->invoke('my_pending_approvals', $user, ['limit' => 0]))
        ->toThrow(ValidationException::class);

    expect(fn () => $registry->invoke('my_pending_approvals', $user, ['limit' => 51]))
        ->toThrow(ValidationException::class);

    expect(fn () => $registry->invoke('my_vehicle_loans', $user, ['status' => 'hapus']))
        ->toThrow(ValidationException::class);
});

it('filters vehicle loans by status inside the query', function () {
    $user = selfServiceUser();
    $draft = selfServiceLoan($user, ['status' => 'draft']);
    selfServiceLoan($user, ['status' => 'returned']);

    $result = selfServiceRegistry()->invoke('my_vehicle_loans', $user, ['status' => 'draft']);
    $codes = collect($result->data['loans'])->pluck('loan_code')->all();

    expect($codes)->toBe([$draft->code])
        ->and($result->rowCount)->toBe(1);
});

it('projects an allowlist without sensitive fields and truncates free text to 200 characters', function () {
    $user = selfServiceUser();
    $longPurpose = str_repeat('Tujuan panjang ', 40);
    selfServiceLoan($user, ['purpose' => $longPurpose]);
    selfServicePendingStep($user, str_repeat('Catatan ', 60));

    $registry = selfServiceRegistry();

    $loan = $registry->invoke('my_vehicle_loans', $user, [])->data['loans'][0];
    $approval = $registry->invoke('my_pending_approvals', $user, [])->data['approvals'][0];

    expect(array_keys($loan))->toEqualCanonicalizing([
        'loan_code', 'status', 'vehicle_name', 'plate_number', 'start_at', 'end_at', 'branch_name', 'purpose',
    ])
        ->and(mb_strlen($loan['purpose']))->toBeLessThanOrEqual(200)
        ->and(array_keys($approval))->toEqualCanonicalizing([
            'id', 'document_type', 'document_number', 'status', 'step_name', 'submitted_at',
        ])
        ->and(json_encode([$loan, $approval]))->not->toContain('email')
        ->and(json_encode([$loan, $approval]))->not->toContain('phone')
        ->and(json_encode([$loan, $approval]))->not->toContain('license');
});

it('registers both tools with the expected metadata', function () {
    $pending = app(MyPendingApprovalsTool::class);
    $loans = app(MyVehicleLoansTool::class);

    expect($pending->name())->toBe('my_pending_approvals')
        ->and($pending->requiresAuthOnly())->toBeTrue()
        ->and($pending->permissionsAny())->toBe([])
        ->and($pending->scopeMode())->toBe('owner')
        ->and($pending->inputSchema()['additionalProperties'])->toBeFalse()
        ->and($loans->name())->toBe('my_vehicle_loans')
        ->and($loans->permissionsAny())->toBe(['vehicle_loan'])
        ->and($loans->scopeMode())->toBe('owner')
        ->and($loans->inputSchema()['additionalProperties'])->toBeFalse();
});

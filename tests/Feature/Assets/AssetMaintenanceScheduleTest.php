<?php

use App\Actions\AssetMaintenances\GenerateScheduledAssetMaintenancesAction;
use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\AssetMaintenanceSchedule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Menu;
use App\Models\Permission;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\artisan;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('asset-maintenance-schedules');

/**
 * @param  list<string>  $permissions
 */
function scheduleUser(Company $company, array $permissions = [
    'asset_maintenance_schedule',
    'asset_maintenance_schedule.create',
    'asset_maintenance_schedule.edit',
    'asset_maintenance_schedule.delete',
], ?Branch $branch = null): User
{
    $user = createCompanyUser($company, $permissions);

    if ($branch !== null && $user->employee !== null) {
        Employment::query()
            ->where('employee_id', $user->employee->id)
            ->update(['branch_id' => $branch->id, 'company_id' => $company->id, 'is_current' => true]);
    }

    return $user->fresh() ?? $user;
}

function companyEmployee(Company $company, Branch $branch, ?User $user = null): Employee
{
    $employee = Employee::factory()->create(['user_id' => $user?->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    return $employee;
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA1 = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchA2 = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);

    $this->assetA1 = Asset::factory()->create(['branch_id' => $this->branchA1->id, 'asset_code' => 'FA-2027-0001']);
    $this->assetA2 = Asset::factory()->create(['branch_id' => $this->branchA2->id, 'asset_code' => 'FA-2027-0002']);
    $this->assetB = Asset::factory()->create(['branch_id' => $this->branchB->id, 'asset_code' => 'FA-2027-0003']);

    $this->assigneeUser = User::factory()->create();
    $this->employeeA1 = companyEmployee($this->companyA, $this->branchA1, $this->assigneeUser);
    $this->employeeB = companyEmployee($this->companyB, $this->branchB);
});

test('permissions and menu are registered and permissions are not auto-granted', function () {
    Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
    Artisan::call('db:seed', ['--class' => MenuSeeder::class, '--force' => true]);

    $parent = Permission::query()->where('name', 'asset_maintenance_schedule')->first();
    expect($parent)->not->toBeNull();
    expect(Permission::query()->where('parent_id', $parent->id)->pluck('name')->sort()->values()->all())->toBe([
        'asset_maintenance_schedule.create',
        'asset_maintenance_schedule.delete',
        'asset_maintenance_schedule.edit',
    ]);

    $assetMenu = Menu::query()->where('name', 'asset')->first();
    $scheduleMenu = Menu::query()->where('name', 'asset_maintenance_schedule')->first();
    expect($scheduleMenu)->not->toBeNull()
        ->and($scheduleMenu->parent_id)->toBe($assetMenu?->id)
        ->and($scheduleMenu->icon)->toBe('CalendarClock')
        ->and($scheduleMenu->url)->toBe('asset-maintenance-schedules');

    $plainUser = createCompanyUser($this->companyA, ['asset_maintenance']);
    Sanctum::actingAs($plainUser);
    getJson('/api/asset-maintenance-schedules')->assertForbidden();
});

test('crud lifecycle works using ulid route keys and rejects numeric ids', function () {
    Sanctum::actingAs(scheduleUser($this->companyA, [
        'asset_maintenance_schedule',
        'asset_maintenance_schedule.create',
        'asset_maintenance_schedule.edit',
        'asset_maintenance_schedule.delete',
        'view_all_branches',
    ]));

    $created = postJson('/api/asset-maintenance-schedules', [
        'asset_id' => $this->assetA1->id,
        'title' => 'Chiller Filter Inspection',
        'maintenance_type' => 'preventive',
        'frequency' => 'custom_days',
        'interval_days' => 45,
        'next_due_date' => '2027-07-01',
        'estimated_cost' => 250000,
        'assigned_to_employee_id' => $this->employeeA1->id,
        'notes' => 'Replace intake filter pads',
        'is_active' => true,
    ])->assertCreated()
        ->assertJsonPath('data.title', 'Chiller Filter Inspection')
        ->assertJsonPath('data.frequency', 'custom_days')
        ->assertJsonPath('data.interval_days', 45)
        ->assertJsonPath('data.branch_id', $this->branchA1->id)
        ->json('data');

    expect($created['ulid'])->toBeString()->toHaveLength(26);

    getJson("/api/asset-maintenance-schedules/{$created['id']}")->assertNotFound();
    getJson("/api/asset-maintenance-schedules/{$created['ulid']}")
        ->assertOk()
        ->assertJsonPath('data.assigned_to_employee.id', $this->employeeA1->id);

    putJson("/api/asset-maintenance-schedules/{$created['ulid']}", [
        'frequency' => 'monthly',
        'title' => 'Monthly Chiller Service',
    ])->assertOk()
        ->assertJsonPath('data.title', 'Monthly Chiller Service')
        ->assertJsonPath('data.frequency', 'monthly')
        ->assertJsonPath('data.interval_days', null);

    getJson('/api/asset-maintenance-schedules?search=Chiller&frequency=monthly')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $created['ulid']);

    deleteJson("/api/asset-maintenance-schedules/{$created['ulid']}")->assertOk();
    expect(AssetMaintenanceSchedule::query()->count())->toBe(0);
});

test('validates interval_days when frequency is custom_days on store and update', function () {
    Sanctum::actingAs(scheduleUser($this->companyA, [
        'asset_maintenance_schedule',
        'asset_maintenance_schedule.create',
        'asset_maintenance_schedule.edit',
        'view_all_branches',
    ]));

    postJson('/api/asset-maintenance-schedules', [
        'asset_id' => $this->assetA1->id,
        'title' => 'Custom Interval Check',
        'maintenance_type' => 'calibration',
        'frequency' => 'custom_days',
        'next_due_date' => '2027-07-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['interval_days']);

    $schedule = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $this->assetA1->id,
        'frequency' => 'monthly',
        'interval_days' => null,
    ]);

    putJson("/api/asset-maintenance-schedules/{$schedule->ulid}", [
        'frequency' => 'custom_days',
    ])->assertUnprocessable()->assertJsonValidationErrors(['interval_days']);
});

test('enforces granular permissions and exposes scoped options without asset or employee permissions', function () {
    $viewer = scheduleUser($this->companyA, ['asset_maintenance_schedule', 'view_all_branches']);
    Sanctum::actingAs($viewer);

    getJson('/api/asset-maintenance-schedules/assets')
        ->assertOk()
        ->assertJsonCount(2, 'data');
    getJson('/api/asset-maintenance-schedules/employees')
        ->assertOk()
        ->assertJsonFragment(['id' => $this->employeeA1->id]);

    $schedule = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $this->assetA1->id,
        'next_due_date' => '2027-01-01',
    ]);

    postJson('/api/asset-maintenance-schedules', [])->assertForbidden();
    putJson("/api/asset-maintenance-schedules/{$schedule->ulid}", ['title' => 'Blocked'])->assertForbidden();
    deleteJson("/api/asset-maintenance-schedules/{$schedule->ulid}")->assertForbidden();
    postJson("/api/asset-maintenance-schedules/{$schedule->ulid}/generate")->assertForbidden();
});

test('enforces company isolation and anti-oracle payload reference checks', function () {
    $scheduleB = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyB->id,
        'branch_id' => $this->branchB->id,
        'asset_id' => $this->assetB->id,
        'next_due_date' => '2027-01-01',
    ]);

    Sanctum::actingAs(scheduleUser($this->companyA, [
        'asset_maintenance_schedule',
        'asset_maintenance_schedule.create',
        'asset_maintenance_schedule.edit',
        'asset_maintenance_schedule.delete',
        'view_all_branches',
    ]));

    getJson('/api/asset-maintenance-schedules')->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/asset-maintenance-schedules/{$scheduleB->ulid}")->assertNotFound();
    putJson("/api/asset-maintenance-schedules/{$scheduleB->ulid}", ['title' => 'Blocked'])->assertNotFound();
    deleteJson("/api/asset-maintenance-schedules/{$scheduleB->ulid}")->assertNotFound();
    postJson("/api/asset-maintenance-schedules/{$scheduleB->ulid}/generate")->assertNotFound();

    foreach ([
        ['asset_id' => $this->assetB->id],
        ['asset_id' => "0{$this->assetB->id}"],
        ['asset_id' => "{$this->assetB->id}.0"],
        ['asset_id' => [$this->assetB->id]],
        ['asset_id' => $this->assetA1->id, 'assigned_to_employee_id' => $this->employeeB->id],
    ] as $payload) {
        postJson('/api/asset-maintenance-schedules', $payload)
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    Sanctum::actingAs(scheduleUser($this->companyA, [
        'asset_maintenance_schedule',
        'view_all_companies',
        'view_all_branches',
    ]));

    getJson("/api/asset-maintenance-schedules/{$scheduleB->ulid}", [
        'X-Company-Id' => (string) $this->companyB->id,
    ])->assertOk();
});

test('enforces branch isolation for branch-scoped operators', function () {
    $scheduleA1 = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $this->assetA1->id,
    ]);
    $scheduleA2 = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA2->id,
        'asset_id' => $this->assetA2->id,
    ]);

    $operator = scheduleUser($this->companyA, [
        'asset_maintenance_schedule',
        'asset_maintenance_schedule.create',
        'asset_maintenance_schedule.edit',
        'asset_maintenance_schedule.delete',
    ], $this->branchA1);

    Sanctum::actingAs($operator);

    getJson('/api/asset-maintenance-schedules')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $scheduleA1->ulid);

    getJson('/api/asset-maintenance-schedules/assets')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->assetA1->id);

    getJson("/api/asset-maintenance-schedules/{$scheduleA2->ulid}")->assertNotFound();

    postJson('/api/asset-maintenance-schedules', [
        'asset_id' => $this->assetA2->id,
        'title' => 'Cross Branch Blocked',
        'maintenance_type' => 'preventive',
        'frequency' => 'monthly',
        'next_due_date' => '2027-07-01',
    ])->assertNotFound();
});

test('rejects assignee from another branch for branch-scoped operators', function () {
    $employeeA2 = companyEmployee($this->companyA, $this->branchA2);
    $operator = scheduleUser($this->companyA, [
        'asset_maintenance_schedule',
        'asset_maintenance_schedule.create',
        'asset_maintenance_schedule.edit',
    ], $this->branchA1);

    Sanctum::actingAs($operator);

    postJson('/api/asset-maintenance-schedules', [
        'asset_id' => $this->assetA1->id,
        'title' => 'Cross Branch Assignee',
        'maintenance_type' => 'preventive',
        'frequency' => 'monthly',
        'next_due_date' => '2027-07-01',
        'assigned_to_employee_id' => $employeeA2->id,
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    $created = postJson('/api/asset-maintenance-schedules', [
        'asset_id' => $this->assetA1->id,
        'title' => 'Same Branch Assignee',
        'maintenance_type' => 'preventive',
        'frequency' => 'monthly',
        'next_due_date' => '2027-07-01',
        'assigned_to_employee_id' => $this->employeeA1->id,
    ])->assertCreated();

    $scheduleUlid = (string) $created->json('data.ulid');

    putJson("/api/asset-maintenance-schedules/{$scheduleUlid}", [
        'assigned_to_employee_id' => $employeeA2->id,
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    $allBranches = scheduleUser($this->companyA, [
        'asset_maintenance_schedule',
        'asset_maintenance_schedule.create',
        'view_all_branches',
    ], $this->branchA1);
    Sanctum::actingAs($allBranches);

    postJson('/api/asset-maintenance-schedules', [
        'asset_id' => $this->assetA1->id,
        'title' => 'All Branches Assignee',
        'maintenance_type' => 'preventive',
        'frequency' => 'monthly',
        'next_due_date' => '2027-07-01',
        'assigned_to_employee_id' => $employeeA2->id,
    ])->assertCreated();
});

test('generator is idempotent, avoids month overflow, handles all frequencies, and notifies assignee', function () {
    $monthlyJan31 = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $this->assetA1->id,
        'title' => 'Compressor Oil Service',
        'maintenance_type' => 'preventive',
        'frequency' => 'monthly',
        'interval_days' => null,
        'next_due_date' => '2027-01-31',
        'estimated_cost' => 150000,
        'assigned_to_employee_id' => $this->employeeA1->id,
        'is_active' => true,
    ]);

    $leapYear = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $this->assetA1->id,
        'title' => 'Leap Year Inspection',
        'frequency' => 'monthly',
        'interval_days' => null,
        'next_due_date' => '2028-01-31',
        'is_active' => true,
    ]);

    $customDays = AssetMaintenanceSchedule::factory()->customDays(10)->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $this->assetA1->id,
        'title' => 'Pump Pressure Check',
        'next_due_date' => '2027-01-20',
        'is_active' => true,
    ]);

    $inactive = AssetMaintenanceSchedule::factory()->inactive()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $this->assetA1->id,
        'next_due_date' => '2027-01-01',
    ]);

    $otherCompany = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyB->id,
        'branch_id' => $this->branchB->id,
        'asset_id' => $this->assetB->id,
        'next_due_date' => '2027-01-31',
        'is_active' => true,
    ]);

    $trashedAsset = Asset::factory()->create(['branch_id' => $this->branchA1->id]);
    $trashedAssetSchedule = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $trashedAsset->id,
        'next_due_date' => '2027-01-31',
        'is_active' => true,
    ]);
    $trashedAsset->delete();

    // Dry run must not mutate DB.
    artisan('asset-maintenance:generate-scheduled', [
        '--date' => '2027-01-31',
        '--company' => (string) $this->companyA->id,
        '--dry-run' => true,
    ])->assertSuccessful();

    expect(AssetMaintenance::query()->count())->toBe(0)
        ->and($monthlyJan31->fresh()->last_generated_for_date)->toBeNull();

    // First real run generates monthlyJan31 and customDays (advancing past backlog) only.
    artisan('asset-maintenance:generate-scheduled', [
        '--date' => '2027-01-31',
        '--company' => (string) $this->companyA->id,
    ])->assertSuccessful();

    expect(AssetMaintenance::query()->count())->toBe(2)
        ->and($monthlyJan31->fresh()->last_generated_for_date?->toDateString())->toBe('2027-01-31')
        ->and($monthlyJan31->fresh()->next_due_date->toDateString())->toBe('2027-02-28')
        ->and($customDays->fresh()->last_generated_for_date?->toDateString())->toBe('2027-01-20')
        ->and($customDays->fresh()->next_due_date->toDateString())->toBe('2027-02-09')
        ->and($inactive->fresh()->last_generated_for_date)->toBeNull()
        ->and($otherCompany->fresh()->last_generated_for_date)->toBeNull()
        ->and($trashedAssetSchedule->fresh()->last_generated_for_date)->toBeNull();

    expect(DatabaseNotification::query()
        ->where('notifiable_id', $this->assigneeUser->id)
        ->count())->toBe(1);

    // Running twice on the same day creates zero duplicates.
    artisan('asset-maintenance:generate-scheduled', [
        '--date' => '2027-01-31',
        '--company' => (string) $this->companyA->id,
    ])->assertSuccessful();

    expect(AssetMaintenance::query()->count())->toBe(2)
        ->and(DatabaseNotification::query()
            ->where('notifiable_id', $this->assigneeUser->id)
            ->count())->toBe(1);

    // Leap year check: 2028-01-31 advances to 2028-02-29.
    $result = app(GenerateScheduledAssetMaintenancesAction::class)
        ->generateForSchedule($leapYear, CarbonImmutable::parse('2028-01-31'));
    expect($result['outcome'])->toBe('generated')
        ->and($result['next_due_date'])->toBe('2028-02-29');

    // Remaining frequencies advance cleanly.
    $base = CarbonImmutable::parse('2027-01-31');
    expect((new AssetMaintenanceSchedule(['frequency' => 'weekly']))->computeNextDueDate($base)->toDateString())->toBe('2027-02-07')
        ->and((new AssetMaintenanceSchedule(['frequency' => 'quarterly']))->computeNextDueDate($base)->toDateString())->toBe('2027-04-30')
        ->and((new AssetMaintenanceSchedule(['frequency' => 'semi_annual']))->computeNextDueDate($base)->toDateString())->toBe('2027-07-31')
        ->and((new AssetMaintenanceSchedule(['frequency' => 'annual']))->computeNextDueDate(CarbonImmutable::parse('2028-02-29'))->toDateString())->toBe('2029-02-28');
});

test('command validates date and company options and scheduler registers daily withoutOverlapping', function () {
    artisan('asset-maintenance:generate-scheduled', ['--date' => '2027-02-30'])->assertFailed();
    artisan('asset-maintenance:generate-scheduled', ['--company' => 'abc'])->assertFailed();

    $event = collect(app(Schedule::class)->events())->first(
        fn (Event $event): bool => str_contains((string) $event->command, 'asset-maintenance:generate-scheduled'),
    );

    expect($event)->not->toBeNull()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expression)->toBe('0 6 * * *');
});

test('manual generate endpoint creates one record and rejects repeat, inactive, and not-due schedules', function () {
    Sanctum::actingAs(scheduleUser($this->companyA, [
        'asset_maintenance_schedule',
        'asset_maintenance_schedule.edit',
        'view_all_branches',
    ]));

    $due = AssetMaintenanceSchedule::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $this->assetA1->id,
        'frequency' => 'monthly',
        'interval_days' => null,
        'next_due_date' => '2027-01-31',
        'is_active' => true,
    ]);

    postJson("/api/asset-maintenance-schedules/{$due->ulid}/generate", ['date' => '2027-01-31'])
        ->assertCreated()
        ->assertJsonPath('schedule.last_generated_for_date', '2027-01-31')
        ->assertJsonPath('schedule.next_due_date', '2027-02-28');

    postJson("/api/asset-maintenance-schedules/{$due->ulid}/generate", ['date' => '2027-01-31'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'asset_maintenance_schedule.not_due');

    $inactive = AssetMaintenanceSchedule::factory()->inactive()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA1->id,
        'asset_id' => $this->assetA1->id,
        'next_due_date' => '2027-01-31',
    ]);

    postJson("/api/asset-maintenance-schedules/{$inactive->ulid}/generate", ['date' => '2027-01-31'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'asset_maintenance_schedule.inactive');

    expect(AssetMaintenance::query()->count())->toBe(1);
});

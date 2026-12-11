<?php

use App\Events\ApprovalRequestApproved;
use App\Listeners\DispatchGenericNotification;
use App\Models\ApprovalRequest;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use App\Models\VehicleDriver;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanPickup;
use App\Models\VehicleLoanReturn;
use App\Models\VehicleUnit;
use App\Support\Database\NotificationTargetUrlUlidMigrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ulid');

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    config()->set('vehicle_loan.photo_disk', 'local');
});

/**
 * @return array<string, class-string>
 */
function vehicleLoanUlidModels(): array
{
    return [
        'vehicle_units' => VehicleUnit::class,
        'vehicle_drivers' => VehicleDriver::class,
        'vehicle_loans' => VehicleLoan::class,
        'vehicle_loan_pickups' => VehicleLoanPickup::class,
        'vehicle_loan_returns' => VehicleLoanReturn::class,
    ];
}

/**
 * @param  list<string>  $permissions
 */
function vehicleLoanUlidActor(array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($permissions !== []) {
        $permissionIds = collect($permissions)->map(
            fn (string $name): int => Permission::firstOrCreate(
                ['name' => $name],
                ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
            )->id,
        );

        $employee->permissions()->sync($permissionIds->all());
    }

    Sanctum::actingAs($user, ['*']);

    return $user;
}

test('kelima tabel armada memiliki kolom ulid NOT NULL UNIQUE dan route key ulid', function () {
    foreach (vehicleLoanUlidModels() as $table => $model) {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeFalse()
            ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

        $record = $model::factory()->create();

        expect($record->ulid)->toBeString()->toHaveLength(26)
            ->and($record->ulid)->toBe(strtolower($record->ulid))
            ->and((new $model)->getRouteKeyName())->toBe('ulid');
    }
});

test('route binding kelima model memakai ulid dan fallback numerik mengikuti konfigurasi', function () {
    foreach (vehicleLoanUlidModels() as $model) {
        $record = $model::factory()->create();

        config(['ulid.numeric_route_fallback' => false]);

        expect((new $model)->resolveRouteBinding($record->ulid)?->getKey())->toBe($record->id)
            ->and((new $model)->resolveRouteBinding((string) $record->id))->toBeNull();

        config(['ulid.numeric_route_fallback' => true]);

        expect((new $model)->resolveRouteBinding((string) $record->id)?->getKey())->toBe($record->id);
    }
});

test('master unit dan driver mengekspos id + ulid serta menolak id numerik saat fallback nonaktif', function () {
    vehicleLoanUlidActor(['vehicle_loan.master']);

    $unit = VehicleUnit::factory()->create();
    $driver = VehicleDriver::factory()->create();

    getJson("/api/vehicle-units/{$unit->ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $unit->id)
        ->assertJsonPath('data.ulid', $unit->ulid);

    getJson("/api/vehicle-drivers/{$driver->ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $driver->id)
        ->assertJsonPath('data.ulid', $driver->ulid);

    config(['ulid.numeric_route_fallback' => false]);

    getJson("/api/vehicle-units/{$unit->id}")->assertNotFound();
    getJson("/api/vehicle-drivers/{$driver->id}")->assertNotFound();
});

test('update lewat ulid mengabaikan PK sendiri pada aturan unique master armada', function () {
    vehicleLoanUlidActor(['vehicle_loan.master']);

    $unit = VehicleUnit::factory()->create();
    $driver = VehicleDriver::factory()->create();

    putJson("/api/vehicle-units/{$unit->ulid}", [
        'asset_id' => $unit->asset_id,
        'plate_number' => $unit->plate_number,
        'vehicle_type' => $unit->vehicle_type,
        'capacity' => $unit->capacity,
        'is_active' => $unit->is_active,
    ])->assertOk()->assertJsonPath('data.ulid', $unit->ulid);

    putJson("/api/vehicle-drivers/{$driver->ulid}", [
        'employee_id' => $driver->employee_id,
        'license_number' => $driver->license_number,
        'license_type' => $driver->license_type,
        'license_expiry' => $driver->license_expiry?->toDateString(),
        'is_active' => $driver->is_active,
    ])->assertOk()->assertJsonPath('data.ulid', $driver->ulid);
});

test('vehicle loan show menerima ulid dan menolak id numerik saat fallback nonaktif', function () {
    $user = vehicleLoanUlidActor(['vehicle_loan']);
    $loan = VehicleLoan::factory()->create(['requester_id' => $user->id]);

    getJson("/api/vehicle-loans/{$loan->ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $loan->id)
        ->assertJsonPath('data.ulid', $loan->ulid);

    config(['ulid.numeric_route_fallback' => false]);

    getJson("/api/vehicle-loans/{$loan->id}")->assertNotFound();
});

test('foto pickup dan return memakai ulid record pada route binding', function () {
    $user = vehicleLoanUlidActor(['vehicle_loan', 'vehicle_loan.security']);

    $loan = VehicleLoan::factory()->create([
        'requester_id' => $user->id,
        'status' => 'pickup_done',
    ]);

    Storage::disk('local')->put('vehicle-loans/pickups/selfie.jpg', 'selfie-bytes');
    Storage::disk('local')->put('vehicle-loans/returns/handover.jpg', 'handover-bytes');

    $pickup = VehicleLoanPickup::factory()->create([
        'vehicle_loan_id' => $loan->id,
        'requester_id' => $user->id,
        'selfie_photo_path' => 'vehicle-loans/pickups/selfie.jpg',
        'key_handover_at' => now(),
    ]);

    $return = VehicleLoanReturn::factory()->create([
        'pickup_id' => $pickup->id,
        'vehicle_loan_id' => $loan->id,
        'returner_id' => $user->id,
        'handover_photo_path' => 'vehicle-loans/returns/handover.jpg',
    ]);

    get("/api/vehicle-loans/photos/pickups/{$pickup->ulid}")->assertOk();
    get("/api/vehicle-loans/photos/returns/{$return->ulid}/handover")->assertOk();

    config(['ulid.numeric_route_fallback' => false]);

    get("/api/vehicle-loans/photos/pickups/{$pickup->id}")->assertNotFound();
    get("/api/vehicle-loans/photos/returns/{$return->id}/handover")->assertNotFound();
});

test('otorisasi cabang dan perusahaan tetap berlaku pada URL ber-ulid', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $reviewer = vehicleLoanUlidActor(['vehicle_loan', 'vehicle_loan.security']);

    Employment::factory()->create([
        'employee_id' => $reviewer->employee->id,
        'branch_id' => $branchA->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    $sameBranchLoan = VehicleLoan::factory()->create(['branch_id' => $branchA->id]);
    $otherBranchLoan = VehicleLoan::factory()->create(['branch_id' => $branchB->id]);

    getJson("/api/vehicle-loans/{$sameBranchLoan->ulid}")->assertOk();
    getJson("/api/vehicle-loans/{$otherBranchLoan->ulid}")->assertForbidden();

    $index = getJson('/api/vehicle-loans?per_page=100')->assertOk();
    $ulids = collect($index->json('data'))->pluck('ulid');

    expect($ulids)->toContain($sameBranchLoan->ulid)
        ->and($ulids)->not->toContain($otherBranchLoan->ulid);
});

test('DispatchGenericNotification mengarahkan target_url vehicle loan ke ulid', function () {
    $submitter = vehicleLoanUlidActor([]);
    $loan = VehicleLoan::factory()->create(['requester_id' => $submitter->id]);

    $approval = ApprovalRequest::factory()->create([
        'approvable_type' => VehicleLoan::class,
        'approvable_id' => $loan->id,
        'submitted_by' => $submitter->id,
        'status' => 'approved',
    ]);

    app(DispatchGenericNotification::class)->handleApproved(
        new ApprovalRequestApproved($approval, $submitter->id, true),
    );

    $notification = DatabaseNotification::query()
        ->where('notifiable_id', $submitter->id)
        ->where('data->event_key', 'approval.request.approved')
        ->whereNull('data->channel')
        ->first();

    expect($notification)->not->toBeNull()
        ->and($notification->data['target_url'])->toBe("/vehicle-loans/{$loan->ulid}");
});

test('NotificationTargetUrlUlidMigrator mengonversi target_url vehicle loan secara idempoten', function () {
    $loan = VehicleLoan::factory()->create();
    $notificationId = (string) Str::uuid();

    DB::table('notifications')->insert([
        'id' => $notificationId,
        'type' => 'App\\Notifications\\GenericAppNotification',
        'notifiable_type' => 'App\\Models\\User',
        'notifiable_id' => 1,
        'data' => json_encode(['target_url' => "/vehicle-loans/{$loan->id}"], JSON_UNESCAPED_SLASHES),
        'dedupe_key' => 'ulid-vehicle-loan-' . $notificationId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(1)
        ->and(NotificationTargetUrlUlidMigrator::migrate())->toBe(0);

    $stored = json_decode(
        (string) DB::table('notifications')->where('id', $notificationId)->value('data'),
        true,
    );

    expect($stored['target_url'])->toBe("/vehicle-loans/{$loan->ulid}");
});

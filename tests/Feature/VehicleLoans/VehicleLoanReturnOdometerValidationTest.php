<?php

use App\Models\User;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanPickup;
use App\Models\VehicleLoanReturn;
use App\Models\VehicleUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesTestUserWithPermissions;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class, CreatesTestUserWithPermissions::class)->group('vehicle-loans');

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    config()->set('vehicle_loan.photo_disk', 'local');

    $this->user = $this->createTestUserWithPermissions([
        'vehicle_loan',
        'vehicle_loan.request',
        'vehicle_loan.pickup',
        'vehicle_loan.return',
    ]);

    Sanctum::actingAs($this->user, ['*']);
});

/**
 * Pickup mandiri untuk satu kendaraan. Setiap test membuat datanya sendiri.
 */
function odometerPickupForUnit(User $requester, VehicleUnit $unit): VehicleLoanPickup
{
    $loan = VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'approved_by' => $requester->id,
        'status' => 'pickup_done',
        'vehicle_unit_id' => $unit->id,
    ]);

    Storage::disk('local')->put('vehicle-loans/pickups/odometer.jpg', 'image-bytes');

    return $loan->pickup()->create([
        'requester_id' => $requester->id,
        'photo_mode' => 'with_driver',
        'selfie_photo_path' => 'vehicle-loans/pickups/odometer.jpg',
        'selfie_photo_name' => 'selfie.jpg',
        'picked_at' => now(),
        'key_handover_at' => now(),
    ]);
}

/**
 * Pengembalian terdahulu untuk kendaraan yang sama (acuan odometer).
 */
function odometerPriorReturn(User $requester, VehicleUnit $unit, array $attributes): void
{
    $pickup = odometerPickupForUnit($requester, $unit);

    VehicleLoanReturn::factory()->create(array_merge([
        'pickup_id' => $pickup->id,
        'vehicle_loan_id' => $pickup->vehicle_loan_id,
        'returner_id' => $requester->id,
        'returned_at' => now()->subDay(),
    ], $attributes));
}

/**
 * Body pengembalian yang valid, hanya odometer_end yang dikirim seperti form.
 *
 * @return array<string, mixed>
 */
function odometerReturnPayload(User $requester, array $overrides = []): array
{
    $handover = completedChunkedUpload($requester, 'vehicle_loan_handover_photo', 'handover.jpg');
    $condition = completedChunkedUpload($requester, 'vehicle_loan_condition_photo', 'condition.jpg');

    return array_merge([
        'handover_upload_id' => $handover->id,
        'condition_upload_id' => $condition->id,
        'incident' => false,
    ], $overrides);
}

it('accepts a reasonable odometer_end when the vehicle has no prior return', function () {
    $unit = VehicleUnit::factory()->create();
    $pickup = odometerPickupForUnit($this->user, $unit);

    postJson(
        "/api/vehicle-loans/pickups/{$pickup->ulid}/returns",
        odometerReturnPayload($this->user, ['odometer_end' => 100000]),
        ['X-Locale' => 'id'],
    )->assertCreated();

    expect(VehicleLoanReturn::query()->where('pickup_id', $pickup->id)->value('odometer_end'))
        ->toBe(100000);
});

it('does not fail with a gte error when odometer_start is not sent', function () {
    $unit = VehicleUnit::factory()->create();
    $pickup = odometerPickupForUnit($this->user, $unit);

    $response = postJson(
        "/api/vehicle-loans/pickups/{$pickup->ulid}/returns",
        odometerReturnPayload($this->user, ['odometer_end' => 100000]),
        ['X-Locale' => 'en'],
    );

    $response->assertCreated();
    expect($response->json('errors.odometer_end'))->toBeNull();
});

it('rejects an odometer_end lower than the last return of the same vehicle with the reference in the id message', function () {
    $unit = VehicleUnit::factory()->create();
    odometerPriorReturn($this->user, $unit, ['odometer_end' => 120000]);
    $pickup = odometerPickupForUnit($this->user, $unit);

    $response = postJson(
        "/api/vehicle-loans/pickups/{$pickup->ulid}/returns",
        odometerReturnPayload($this->user, ['odometer_end' => 119999]),
        ['X-Locale' => 'id'],
    );

    $response->assertUnprocessable();
    expect($response->json('errors.odometer_end.0'))
        ->toBe('Odometer akhir tidak boleh lebih kecil dari 120.000 km (pengembalian terakhir).');
    expect(VehicleLoanReturn::query()->where('pickup_id', $pickup->id)->exists())->toBeFalse();
});

it('rejects a lower odometer_end with the reference in the english message', function () {
    $unit = VehicleUnit::factory()->create();
    odometerPriorReturn($this->user, $unit, ['odometer_end' => 120000]);
    $pickup = odometerPickupForUnit($this->user, $unit);

    $response = postJson(
        "/api/vehicle-loans/pickups/{$pickup->ulid}/returns",
        odometerReturnPayload($this->user, ['odometer_end' => 119999]),
        ['X-Locale' => 'en'],
    );

    $response->assertUnprocessable();
    expect($response->json('errors.odometer_end.0'))
        ->toBe('The final odometer may not be less than 120.000 km (last return).');
});

it('accepts an odometer_end equal to the last return reading', function () {
    $unit = VehicleUnit::factory()->create();
    odometerPriorReturn($this->user, $unit, ['odometer_end' => 120000]);
    $pickup = odometerPickupForUnit($this->user, $unit);

    postJson(
        "/api/vehicle-loans/pickups/{$pickup->ulid}/returns",
        odometerReturnPayload($this->user, ['odometer_end' => 120000]),
        ['X-Locale' => 'id'],
    )->assertCreated();
});

it('falls back to odometer_start of the last return when its odometer_end is empty', function () {
    $unit = VehicleUnit::factory()->create();
    odometerPriorReturn($this->user, $unit, ['odometer_start' => 90000, 'odometer_end' => null]);
    $pickup = odometerPickupForUnit($this->user, $unit);

    postJson(
        "/api/vehicle-loans/pickups/{$pickup->ulid}/returns",
        odometerReturnPayload($this->user, ['odometer_end' => 89999]),
        ['X-Locale' => 'id'],
    )->assertUnprocessable()
        ->assertJsonPath('errors.odometer_end.0', 'Odometer akhir tidak boleh lebih kecil dari 90.000 km (pengembalian terakhir).');
});

it('ignores returns of other vehicles when checking the reference', function () {
    $unit = VehicleUnit::factory()->create();
    $otherUnit = VehicleUnit::factory()->create();
    odometerPriorReturn($this->user, $otherUnit, ['odometer_end' => 500000]);
    $pickup = odometerPickupForUnit($this->user, $unit);

    postJson(
        "/api/vehicle-loans/pickups/{$pickup->ulid}/returns",
        odometerReturnPayload($this->user, ['odometer_end' => 45230]),
        ['X-Locale' => 'id'],
    )->assertCreated();
});

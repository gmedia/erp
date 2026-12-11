<?php

use App\Models\User;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanPickup;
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
 * Buat pickup mandiri (tanpa bergantung test lain) untuk endpoint returns.
 */
function createPickupForReturnValidation(User $requester): VehicleLoanPickup
{
    $loan = VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'approved_by' => $requester->id,
        'status' => 'pickup_done',
    ]);

    Storage::disk('local')->put('vehicle-loans/pickups/validation.jpg', 'image-bytes');

    return $loan->pickup()->create([
        'requester_id' => $requester->id,
        'photo_mode' => 'with_driver',
        'selfie_photo_path' => 'vehicle-loans/pickups/validation.jpg',
        'selfie_photo_name' => 'selfie.jpg',
        'picked_at' => now(),
        'key_handover_at' => now(),
    ]);
}

it('accepts return handover and condition tokens (the 20 MB limit applies at chunk init)', function () {
    $pickup = createPickupForReturnValidation($this->user);
    $handover = completedChunkedUpload($this->user, 'vehicle_loan_handover_photo', 'handover.jpg');
    $condition = completedChunkedUpload($this->user, 'vehicle_loan_condition_photo', 'condition.jpg');

    $response = postJson("/api/vehicle-loans/pickups/{$pickup->ulid}/returns", [
        'handover_upload_id' => $handover->id,
        'condition_upload_id' => $condition->id,
        'incident' => false,
    ], ['X-Locale' => 'en']);

    $response->assertCreated();
    expect($response->json('errors.handover_upload_id'))->toBeNull();
});

it('rejects a return handover init above 20 MB with an MB message in english', function () {
    $response = postJson('/api/uploads', [
        'purpose' => 'vehicle_loan_handover_photo',
        'file_name' => 'handover.jpg',
        'file_size' => 20 * 1024 * 1024 + 1,
    ], ['X-Locale' => 'en']);

    $response->assertUnprocessable();
    expect($response->json('errors.file_size.0'))
        ->toBe('The file may not be greater than 20 MB.')
        ->not->toContain('kilobyte');
});

it('shows the 20 MB limit message in indonesian for an oversized return handover init', function () {
    $response = postJson('/api/uploads', [
        'purpose' => 'vehicle_loan_handover_photo',
        'file_name' => 'handover.jpg',
        'file_size' => 20 * 1024 * 1024 + 1,
    ], ['X-Locale' => 'id']);

    $response->assertUnprocessable();
    expect($response->json('errors.file_size.0'))
        ->toBe('Ukuran berkas maksimal 20 MB.')
        ->not->toContain('kilobyte');
});

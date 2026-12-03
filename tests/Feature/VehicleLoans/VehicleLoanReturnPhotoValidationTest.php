<?php

use App\Models\User;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanPickup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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

it('accepts a 19 MB return handover photo (limit raised to 20 MB)', function () {
    $pickup = createPickupForReturnValidation($this->user);

    $response = postJson("/api/vehicle-loans/pickups/{$pickup->id}/returns", [
        'handover_photo' => UploadedFile::fake()->create('handover.jpg', 19 * 1024, 'image/jpeg'),
        'condition_photo' => UploadedFile::fake()->create('condition.jpg', 19 * 1024, 'image/jpeg'),
        'incident' => false,
    ], ['X-Locale' => 'en']);

    expect($response->json('errors.handover_photo'))->toBeNull();
    expect($response->status())->not->toBe(422);
});

it('rejects a return handover photo above 20 MB with a 422 naming the photo attribute', function () {
    $pickup = createPickupForReturnValidation($this->user);

    $response = postJson("/api/vehicle-loans/pickups/{$pickup->id}/returns", [
        'handover_photo' => UploadedFile::fake()->create('handover.jpg', 20481, 'image/jpeg'),
        'condition_photo' => UploadedFile::fake()->image('condition.jpg'),
        'incident' => false,
    ], ['X-Locale' => 'en']);

    $response->assertUnprocessable();
    expect($response->json('errors.handover_photo.0'))
        ->toContain('handover photo')
        ->toContain('20 MB')
        ->not->toContain('kilobyte');
});

it('uses the indonesian photo attribute name for an oversized return photo with X-Locale id', function () {
    $pickup = createPickupForReturnValidation($this->user);

    $response = postJson("/api/vehicle-loans/pickups/{$pickup->id}/returns", [
        'handover_photo' => UploadedFile::fake()->create('handover.jpg', 20481, 'image/jpeg'),
        'condition_photo' => UploadedFile::fake()->image('condition.jpg'),
        'incident' => false,
    ], ['X-Locale' => 'id']);

    $response->assertUnprocessable();
    expect($response->json('errors.handover_photo.0'))
        ->toBe('Ukuran foto serah terima maksimal 20 MB.')
        ->not->toContain('kilobyte');
});

<?php

use App\Models\User;
use App\Models\VehicleLoan;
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
    ]);

    Sanctum::actingAs($this->user, ['*']);
});

/**
 * Loan approved milik user sendiri, dibuat per test (mandiri).
 */
function createApprovedLoanForPickupPhotoLimit(User $requester): VehicleLoan
{
    return VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'approved_by' => $requester->id,
        'status' => 'approved',
    ]);
}

it('accepts a 19 MB pickup selfie photo (limit raised to 20 MB)', function () {
    $loan = createApprovedLoanForPickupPhotoLimit($this->user);

    $response = postJson("/api/vehicle-loans/{$loan->id}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_photo' => UploadedFile::fake()->create('selfie.jpg', 19 * 1024, 'image/jpeg'),
    ]);

    expect($response->json('errors.selfie_photo'))->toBeNull();
    expect($response->status())->not->toBe(422);
});

it('rejects a pickup selfie photo above 20 MB with a 422 naming the photo attribute', function () {
    $loan = createApprovedLoanForPickupPhotoLimit($this->user);

    $response = postJson("/api/vehicle-loans/{$loan->id}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_photo' => UploadedFile::fake()->create('selfie.jpg', 20481, 'image/jpeg'),
    ], ['X-Locale' => 'en']);

    $response->assertUnprocessable();
    expect($response->json('errors.selfie_photo.0'))
        ->toContain('selfie photo')
        ->toContain('20 MB')
        ->not->toContain('kilobyte');
});

it('shows the 20 MB limit message in indonesian for an oversized pickup selfie photo', function () {
    $loan = createApprovedLoanForPickupPhotoLimit($this->user);

    $response = postJson("/api/vehicle-loans/{$loan->id}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_photo' => UploadedFile::fake()->create('selfie.jpg', 20481, 'image/jpeg'),
    ], ['X-Locale' => 'id']);

    $response->assertUnprocessable();
    expect($response->json('errors.selfie_photo.0'))
        ->toBe('Ukuran foto selfie maksimal 20 MB.');
});

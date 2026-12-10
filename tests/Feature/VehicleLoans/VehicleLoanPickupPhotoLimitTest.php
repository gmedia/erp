<?php

use App\Models\User;
use App\Models\VehicleLoan;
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

it('accepts a 19 MB pickup selfie token (the 20 MB limit applies at chunk init)', function () {
    $loan = createApprovedLoanForPickupPhotoLimit($this->user);
    $upload = completedChunkedUpload($this->user, 'vehicle_loan_selfie', 'selfie.jpg', 'image/jpeg', str_repeat('x', 19 * 1024 * 1024));

    $response = postJson("/api/vehicle-loans/{$loan->ulid}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_upload_id' => $upload->id,
    ]);

    $response->assertCreated();
    expect($response->json('errors.selfie_upload_id'))->toBeNull();
});

it('rejects a pickup selfie init above 20 MB with an MB message (chunk init, not multipart)', function () {
    $response = postJson('/api/uploads', [
        'purpose' => 'vehicle_loan_selfie',
        'file_name' => 'selfie.jpg',
        'file_size' => 20 * 1024 * 1024 + 1,
    ], ['X-Locale' => 'en']);

    $response->assertUnprocessable();
    expect($response->json('errors.file_size.0'))
        ->toBe('The file may not be greater than 20 MB.')
        ->not->toContain('kilobyte');
});

it('shows the 20 MB limit message in indonesian for an oversized pickup selfie init', function () {
    $response = postJson('/api/uploads', [
        'purpose' => 'vehicle_loan_selfie',
        'file_name' => 'selfie.jpg',
        'file_size' => 20 * 1024 * 1024 + 1,
    ], ['X-Locale' => 'id']);

    $response->assertUnprocessable();
    expect($response->json('errors.file_size.0'))->toBe('Ukuran berkas maksimal 20 MB.');
});

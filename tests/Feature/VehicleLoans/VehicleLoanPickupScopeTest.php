<?php

use App\Models\VehicleLoan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesTestUserWithPermissions;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class, CreatesTestUserWithPermissions::class)->group('vehicle-loans');

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    config()->set('vehicle_loan.photo_disk', 'local');
});

it('shows only the requester own actionable loans on the pickup queue', function () {
    $requester = $this->createTestUserWithPermissions([
        'vehicle_loan',
        'vehicle_loan.pickup',
    ]);
    $other = $this->createTestUserWithPermissions([
        'vehicle_loan',
        'vehicle_loan.pickup',
    ]);

    $ownApproved = VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'status' => 'approved',
    ]);

    VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'status' => 'draft',
    ]);

    VehicleLoan::factory()->create([
        'requester_id' => $other->id,
        'status' => 'approved',
    ]);

    $alreadyPicked = VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'status' => 'approved',
    ]);
    $alreadyPicked->pickup()->create([
        'requester_id' => $requester->id,
        'photo_mode' => 'with_driver',
        'selfie_photo_path' => 'vehicle-loans/pickups/existing.jpg',
        'selfie_photo_name' => 'existing.jpg',
        'picked_at' => now(),
    ]);

    Sanctum::actingAs($requester, ['*']);

    getJson('/api/vehicle-loans/pickup-queue')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $ownApproved->id)
        ->assertJsonPath('data.0.requester_id', $requester->id);
});

it('returns an empty pickup queue for an operational role without actionable loans', function () {
    $operator = $this->createTestUserWithPermissions([
        'vehicle_loan',
        'vehicle_loan.pickup',
    ]);
    $borrower = $this->createTestUserWithPermissions([
        'vehicle_loan',
        'vehicle_loan.request',
    ]);

    VehicleLoan::factory()->create([
        'requester_id' => $borrower->id,
        'status' => 'approved',
    ]);

    Sanctum::actingAs($operator, ['*']);

    getJson('/api/vehicle-loans/pickup-queue')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('returns an empty pickup queue when the requester has no approved loans', function () {
    $requester = $this->createTestUserWithPermissions([
        'vehicle_loan',
        'vehicle_loan.pickup',
    ]);

    VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'status' => 'draft',
    ]);

    Sanctum::actingAs($requester, ['*']);

    getJson('/api/vehicle-loans/pickup-queue')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('requires the pickup permission to read the pickup queue', function () {
    $viewer = $this->createTestUserWithPermissions(['vehicle_loan']);

    Sanctum::actingAs($viewer, ['*']);

    getJson('/api/vehicle-loans/pickup-queue')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');
});

it('keeps the pickup queue aligned with the pickup action authorization', function () {
    $requester = $this->createTestUserWithPermissions([
        'vehicle_loan',
        'vehicle_loan.pickup',
    ]);
    $other = $this->createTestUserWithPermissions([
        'vehicle_loan',
        'vehicle_loan.pickup',
    ]);

    $ownApproved = VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'status' => 'approved',
    ]);
    $otherApproved = VehicleLoan::factory()->create([
        'requester_id' => $other->id,
        'status' => 'approved',
    ]);

    Sanctum::actingAs($requester, ['*']);

    getJson('/api/vehicle-loans/pickup-queue')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $ownApproved->id);

    $ownSelfie = completedChunkedUpload($requester, 'vehicle_loan_selfie', 'selfie.jpg');

    postJson("/api/vehicle-loans/{$ownApproved->ulid}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_upload_id' => $ownSelfie->id,
    ])->assertCreated();

    // Token baru milik requester yang login (token pertama sudah dipakai). Validasi token
    // lolos, lalu pemeriksaan pemilik loan (403) yang menolak.
    $freshSelfie = completedChunkedUpload($requester, 'vehicle_loan_selfie', 'selfie.jpg');

    postJson("/api/vehicle-loans/{$otherApproved->ulid}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_upload_id' => $freshSelfie->id,
    ])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'vehicle_loan.only_requester_can_perform_action');
});

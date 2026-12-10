<?php

use App\Models\ChunkedUpload;
use App\Models\User;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanPickup;
use App\Models\VehicleLoanReturn;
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
    config()->set('uploads.disk', 'local');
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
 * Listener `creating` yang gagal SEKALI saja lalu diam. Dipakai untuk memaksa
 * kegagalan DB setelah promosi berkas. Dibuat one-shot agar listener yang
 * tertinggal tidak memengaruhi test lain dalam proses yang sama.
 */
function failOnceOnCreating(string $modelClass): object
{
    $state = new class
    {
        public bool $fired = false;
    };

    $modelClass::creating(function () use ($state) {
        if (! $state->fired) {
            $state->fired = true;

            throw new RuntimeException('forced failure after promote');
        }
    });

    return $state;
}

/**
 * Loan approved milik requester, dibuat per test (mandiri).
 */
function approvedLoanForChunkedPhoto(User $requester): VehicleLoan
{
    return VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'approved_by' => $requester->id,
        'status' => 'approved',
    ]);
}

/**
 * Pickup yang sudah diserahkan kuncinya, dibuat per test untuk endpoint returns.
 */
function handedOverPickupForChunkedPhoto(User $requester): VehicleLoanPickup
{
    $loan = VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'approved_by' => $requester->id,
        'status' => 'pickup_done',
    ]);

    return $loan->pickup()->create([
        'requester_id' => $requester->id,
        'photo_mode' => 'with_driver',
        'selfie_photo_path' => 'vehicle-loans/pickups/seed-selfie.jpg',
        'selfie_photo_name' => 'selfie.jpg',
        'picked_at' => now(),
        'key_handover_at' => now(),
    ]);
}

it('promotes the selfie token to the permanent folder and marks it used', function () {
    $loan = approvedLoanForChunkedPhoto($this->user);
    $upload = completedChunkedUpload($this->user, 'vehicle_loan_selfie', 'selfie.jpg');

    postJson("/api/vehicle-loans/{$loan->ulid}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_upload_id' => $upload->id,
    ])->assertCreated();

    $pickup = $loan->fresh()->pickup;
    expect($pickup->selfie_photo_path)->toStartWith('vehicle-loans/pickups/')
        ->and($pickup->selfie_photo_name)->toBe('selfie.jpg')
        ->and(Storage::disk('local')->exists($pickup->selfie_photo_path))->toBeTrue()
        ->and(Storage::disk('local')->exists('tmp/uploads/' . $upload->id))->toBeFalse();

    $upload->refresh();
    expect($upload->status)->toBe(ChunkedUpload::STATUS_USED)
        ->and($upload->used_at)->not->toBeNull();
});

it('keeps the token and leaves no permanent file when the pickup transaction rolls back', function () {
    $loan = approvedLoanForChunkedPhoto($this->user);
    $upload = completedChunkedUpload($this->user, 'vehicle_loan_selfie', 'selfie.jpg');

    // Paksa kegagalan DB SETELAH promosi (promosi sudah memindahkan berkas).
    // withoutExceptionHandling: galat non-validasi sampai ke test, bukan jadi 500.
    $this->withoutExceptionHandling();
    failOnceOnCreating(VehicleLoanPickup::class);

    expect(fn () => postJson("/api/vehicle-loans/{$loan->ulid}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_upload_id' => $upload->id,
    ]))->toThrow(RuntimeException::class);

    // Berkas dikembalikan ke temp, tidak ada berkas permanen yatim, token belum terpakai.
    expect(Storage::disk('local')->files('vehicle-loans/pickups'))->toBe([])
        ->and(Storage::disk('local')->exists('tmp/uploads/' . $upload->id))->toBeTrue();

    $upload->refresh();
    expect($upload->status)->toBe(ChunkedUpload::STATUS_COMPLETED)
        ->and($upload->used_at)->toBeNull();
});

it('keeps both return tokens unused and leaves no permanent photos when the return transaction rolls back', function () {
    $pickup = handedOverPickupForChunkedPhoto($this->user);
    $handover = completedChunkedUpload($this->user, 'vehicle_loan_handover_photo', 'handover.jpg');
    $condition = completedChunkedUpload($this->user, 'vehicle_loan_condition_photo', 'condition.jpg');

    $this->withoutExceptionHandling();
    failOnceOnCreating(VehicleLoanReturn::class);

    expect(fn () => postJson("/api/vehicle-loans/pickups/{$pickup->ulid}/returns", [
        'handover_upload_id' => $handover->id,
        'condition_upload_id' => $condition->id,
        'incident' => false,
    ]))->toThrow(RuntimeException::class);

    expect(Storage::disk('local')->files('vehicle-loans/returns'))->toBe([])
        ->and(Storage::disk('local')->exists('tmp/uploads/' . $handover->id))->toBeTrue()
        ->and(Storage::disk('local')->exists('tmp/uploads/' . $condition->id))->toBeTrue();

    expect($handover->refresh()->used_at)->toBeNull()
        ->and($condition->refresh()->used_at)->toBeNull();
});

it('rejects a selfie token that belongs to another user with 422', function () {
    $loan = approvedLoanForChunkedPhoto($this->user);
    $other = User::factory()->create();
    $foreign = completedChunkedUpload($other, 'vehicle_loan_selfie', 'selfie.jpg');

    postJson("/api/vehicle-loans/{$loan->ulid}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_upload_id' => $foreign->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['selfie_upload_id']);

    expect($loan->fresh()->pickup)->toBeNull();
});

it('returns 404 when another user reads or uploads chunks for a foreign upload', function () {
    $other = User::factory()->create();
    $foreign = completedChunkedUpload($other, 'vehicle_loan_selfie', 'selfie.jpg');

    getJson("/api/uploads/{$foreign->id}")->assertNotFound();
    postJson("/api/uploads/{$foreign->id}/complete")->assertNotFound();
});

it('rejects a token issued for a different purpose with 422', function () {
    $loan = approvedLoanForChunkedPhoto($this->user);
    // Token khusus foto pengembalian dipakai sebagai selfie pengambilan.
    $wrongPurpose = completedChunkedUpload($this->user, 'vehicle_loan_handover_photo', 'handover.jpg');

    postJson("/api/vehicle-loans/{$loan->ulid}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_upload_id' => $wrongPurpose->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['selfie_upload_id']);
});

it('rejects a token that was already used with 422', function () {
    $loan = approvedLoanForChunkedPhoto($this->user);
    $upload = completedChunkedUpload($this->user, 'vehicle_loan_selfie', 'selfie.jpg');
    $upload->update(['status' => ChunkedUpload::STATUS_USED, 'used_at' => now()]);

    postJson("/api/vehicle-loans/{$loan->ulid}/pickups", [
        'photo_mode' => 'with_driver',
        'selfie_upload_id' => $upload->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['selfie_upload_id']);
});

it('still serves photos stored before the chunked upload migration', function () {
    $loan = VehicleLoan::factory()->create([
        'requester_id' => $this->user->id,
        'approved_by' => $this->user->id,
        'status' => 'pickup_done',
    ]);
    Storage::disk('local')->put('vehicle-loans/pickups/legacy-selfie.jpg', 'legacy-bytes');

    $pickup = $loan->pickup()->create([
        'requester_id' => $this->user->id,
        'photo_mode' => 'with_driver',
        'selfie_photo_path' => 'vehicle-loans/pickups/legacy-selfie.jpg',
        'selfie_photo_name' => 'legacy.jpg',
        'picked_at' => now(),
    ]);

    $this->get("/api/vehicle-loans/photos/pickups/{$pickup->ulid}")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg');
});

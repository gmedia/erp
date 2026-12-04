<?php

use App\Models\VehicleLoan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesTestUserWithPermissions;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class, CreatesTestUserWithPermissions::class)->group('vehicle-loans');

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
});

it('returns only the requester own loans when mine=1 is requested', function () {
    $requester = $this->createTestUserWithPermissions(['vehicle_loan', 'vehicle_loan.request']);
    $other = $this->createTestUserWithPermissions(['vehicle_loan', 'vehicle_loan.request']);

    $own = VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'status' => 'approved',
    ]);
    $foreign = VehicleLoan::factory()->create([
        'requester_id' => $other->id,
        'status' => 'approved',
    ]);

    Sanctum::actingAs($requester, ['*']);

    $ids = collect(getJson('/api/vehicle-loans?mine=1')->assertOk()->json('data'))
        ->pluck('id')
        ->all();

    expect($ids)->toContain($own->id)
        ->and($ids)->not->toContain($foreign->id);
});

it('filters the own loans by status when status is requested with mine=1', function () {
    $requester = $this->createTestUserWithPermissions(['vehicle_loan', 'vehicle_loan.request']);

    $approved = VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'status' => 'approved',
    ]);
    $draft = VehicleLoan::factory()->create([
        'requester_id' => $requester->id,
        'status' => 'draft',
    ]);

    Sanctum::actingAs($requester, ['*']);

    $rows = collect(getJson('/api/vehicle-loans?mine=1&status=approved')->assertOk()->json('data'));

    expect($rows->pluck('id')->all())->toContain($approved->id)
        ->and($rows->pluck('id')->all())->not->toContain($draft->id)
        ->and($rows->every(fn (array $row) => $row['status'] === 'approved'))->toBeTrue();
});

it('orders own loans newest first', function () {
    $requester = $this->createTestUserWithPermissions(['vehicle_loan', 'vehicle_loan.request']);

    $older = VehicleLoan::factory()->create(['requester_id' => $requester->id, 'status' => 'draft']);
    $newer = VehicleLoan::factory()->create(['requester_id' => $requester->id, 'status' => 'draft']);

    Sanctum::actingAs($requester, ['*']);

    $ids = collect(getJson('/api/vehicle-loans?mine=1')->assertOk()->json('data'))
        ->pluck('id')
        ->values()
        ->all();

    expect(array_search($newer->id, $ids, true))->toBeLessThan(array_search($older->id, $ids, true));
});

<?php

use App\Models\StockTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class)->group('stock-transfers');

test('factory creates a valid stock transfer', function () {
    $transfer = StockTransfer::factory()->create();

    assertDatabaseHas('stock_transfers', ['id' => $transfer->id]);
});

test('relationships are defined', function () {
    $transfer = StockTransfer::factory()->create();

    expect($transfer->fromWarehouse)->not->toBeNull()
        ->and($transfer->toWarehouse)->not->toBeNull();
});

// Issue #1968: tanggal ini menjadi stock_movements.moved_at (TIMESTAMP), yang menolak 1970-01-01.
test('factory only generates recent transfer and arrival dates', function (string $field) {
    $dates = collect(range(1, 100))
        ->map(fn (): ?string => StockTransfer::factory()->definition()[$field])
        ->filter();

    expect($dates)->not->toBeEmpty()
        ->and($dates->min())->toBeGreaterThanOrEqual(now()->subYears(2)->subDay()->toDateString())
        ->and($dates->max())->toBeLessThanOrEqual(now()->toDateString());
})->with(['transfer_date', 'expected_arrival_date']);

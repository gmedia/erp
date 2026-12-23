<?php

use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockMovement;
use App\Services\StockPostingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class)->group('stock-adjustments');

test('factory creates a valid stock adjustment', function () {
    $adjustment = StockAdjustment::factory()->create();

    assertDatabaseHas('stock_adjustments', ['id' => $adjustment->id]);
});

test('relationships are defined', function () {
    $adjustment = StockAdjustment::factory()->create();

    expect($adjustment->warehouse)->not->toBeNull();
});

test('factory only generates recent adjustment dates', function () {
    $dates = collect(range(1, 100))
        ->map(fn (): string => StockAdjustment::factory()->definition()['adjustment_date']);

    expect($dates->min())->toBeGreaterThanOrEqual(now()->subYears(2)->subDay()->toDateString())
        ->and($dates->max())->toBeLessThanOrEqual(now()->toDateString());
});

// Issue #1968: batas bawah TIMESTAMP MariaDB adalah 1970-01-01 00:00:01 UTC.
test('posting stores the factory date and leaves no movement for the unix epoch date', function () {
    $post = function (array $attributes): StockAdjustment {
        $adjustment = StockAdjustment::factory()->create($attributes + ['status' => 'approved']);
        StockAdjustmentItem::factory()->create([
            'stock_adjustment_id' => $adjustment->id,
            'quantity_adjusted' => 5,
        ]);
        app(StockPostingService::class)->postStockAdjustment($adjustment);

        return $adjustment;
    };

    $adjustment = $post([]);

    expect(StockMovement::query()->sole()->moved_at->toDateString())
        ->toBe($adjustment->adjustment_date->toDateString())
        ->and(fn () => $post(['adjustment_date' => '1970-01-01']))->toThrow(QueryException::class, 'moved_at')
        ->and(StockMovement::query()->count())->toBe(1);
});

test('factory keeps approval fields consistent with the final status', function () {
    $overrides = ['warehouse_id' => 1, 'created_by' => 1, 'inventory_stocktake_id' => null];

    // Status bawaan factory acak, jadi diulang agar setiap kemungkinan status ikut teruji.
    foreach (range(1, 10) as $_) {
        $draft = StockAdjustment::factory()->make([...$overrides, 'status' => 'draft']);
        expect($draft->approved_at)->toBeNull()
            ->and($draft->approved_by)->toBeNull();

        $approved = StockAdjustment::factory()->make([...$overrides, 'status' => 'approved']);
        expect($approved->approved_at)->not->toBeNull()
            ->and($approved->approved_by)->not->toBeNull();
    }
});

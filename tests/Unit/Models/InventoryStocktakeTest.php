<?php

use App\Models\InventoryStocktake;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class)->group('inventory-stocktakes');

test('factory creates a valid inventory stocktake', function () {
    $stocktake = InventoryStocktake::factory()->create();

    assertDatabaseHas('inventory_stocktakes', ['id' => $stocktake->id]);
});

test('relationships are defined', function () {
    $stocktake = InventoryStocktake::factory()->create();

    expect($stocktake->warehouse)->not->toBeNull();
});

test('factory keeps completed fields consistent with the final status', function () {
    $overrides = ['warehouse_id' => 1, 'created_by' => 1, 'product_category_id' => null];

    // Status bawaan factory acak, jadi diulang agar setiap kemungkinan status ikut teruji.
    foreach (range(1, 10) as $_) {
        $open = InventoryStocktake::factory()->make([...$overrides, 'status' => 'in_progress']);
        expect($open->completed_at)->toBeNull()
            ->and($open->completed_by)->toBeNull();

        $completed = InventoryStocktake::factory()->make([...$overrides, 'status' => 'completed']);
        expect($completed->completed_at)->not->toBeNull()
            ->and($completed->completed_by)->not->toBeNull();
    }
});

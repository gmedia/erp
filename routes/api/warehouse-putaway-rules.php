<?php

use App\Http\Controllers\WarehousePutawayRuleController;
use Illuminate\Support\Facades\Route;

// Aturan directed putaway + rekomendasi bin (T5C1-PR2, #1310).
// Parameter rute memakai ULID (route key `ulid`); id numerik hanya untuk payload FK.
Route::middleware('permission:warehouse_putaway_rule,true')->group(function () {
    Route::get('warehouse-putaway-rules', [WarehousePutawayRuleController::class, 'index'])
        ->name('warehouse-putaway-rules.index');
    Route::post('warehouse-putaway-rules', [WarehousePutawayRuleController::class, 'store'])
        ->middleware('permission:warehouse_putaway_rule.create,true')
        ->name('warehouse-putaway-rules.store');
    Route::get('warehouse-putaway-rules/{warehousePutawayRule}', [WarehousePutawayRuleController::class, 'show'])
        ->name('warehouse-putaway-rules.show');
    Route::put('warehouse-putaway-rules/{warehousePutawayRule}', [WarehousePutawayRuleController::class, 'update'])
        ->middleware('permission:warehouse_putaway_rule.edit,true')
        ->name('warehouse-putaway-rules.update');
    Route::delete('warehouse-putaway-rules/{warehousePutawayRule}', [WarehousePutawayRuleController::class, 'destroy'])
        ->middleware('permission:warehouse_putaway_rule.delete,true')
        ->name('warehouse-putaway-rules.destroy');

    Route::post('warehouses/{warehouse}/putaway-recommendations', [WarehousePutawayRuleController::class, 'recommend'])
        ->name('warehouses.putaway-recommendations');
});

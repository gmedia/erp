<?php

use App\Http\Controllers\PlmEco\PlmEcoController;
use Illuminate\Support\Facades\Route;

// PLM / Engineering Change Orders (T9B-PR5, #1677). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:plm_eco,true')->group(function () {
    Route::get('plm-eco', [PlmEcoController::class, 'index'])
        ->name('plm-eco.index');

    Route::get('plm-eco/{engineeringChangeOrder}', [PlmEcoController::class, 'show'])
        ->name('plm-eco.show');

    Route::post('plm-eco', [PlmEcoController::class, 'store'])
        ->middleware('permission:plm_eco.create,true')
        ->name('plm-eco.store');

    Route::put('plm-eco/{engineeringChangeOrder}', [PlmEcoController::class, 'update'])
        ->middleware('permission:plm_eco.edit,true')
        ->name('plm-eco.update');

    Route::delete('plm-eco/{engineeringChangeOrder}', [PlmEcoController::class, 'destroy'])
        ->middleware('permission:plm_eco.delete,true')
        ->name('plm-eco.destroy');

    Route::post('plm-eco/{engineeringChangeOrder}/submit', [PlmEcoController::class, 'submit'])
        ->middleware('permission:plm_eco.edit,true')
        ->name('plm-eco.submit');

    Route::post('plm-eco/{engineeringChangeOrder}/approve', [PlmEcoController::class, 'approve'])
        ->middleware('permission:plm_eco.approve,true')
        ->name('plm-eco.approve');

    Route::post('plm-eco/{engineeringChangeOrder}/reject', [PlmEcoController::class, 'reject'])
        ->middleware('permission:plm_eco.approve,true')
        ->name('plm-eco.reject');

    Route::post('plm-eco/{engineeringChangeOrder}/apply', [PlmEcoController::class, 'apply'])
        ->middleware('permission:plm_eco.apply,true')
        ->name('plm-eco.apply');
});

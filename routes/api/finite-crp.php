<?php

use App\Http\Controllers\FiniteCrp\FiniteCrpController;
use Illuminate\Support\Facades\Route;

// Finite Capacity Scheduling / CRP (T9B-PR1, #1676). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:finite_crp,true')->group(function () {
    Route::get('finite-crp', [FiniteCrpController::class, 'index'])
        ->name('finite-crp.index');

    Route::post('finite-crp/simulate', [FiniteCrpController::class, 'simulate'])
        ->middleware('permission:finite_crp.create,true')
        ->name('finite-crp.simulate');

    Route::get('finite-crp/{workCenterScheduleRun}', [FiniteCrpController::class, 'show'])
        ->name('finite-crp.show');

    Route::post('finite-crp/{workCenterScheduleRun}/apply', [FiniteCrpController::class, 'apply'])
        ->middleware('permission:finite_crp.apply,true')
        ->name('finite-crp.apply');

    Route::delete('finite-crp/{workCenterScheduleRun}', [FiniteCrpController::class, 'destroy'])
        ->middleware('permission:finite_crp.delete,true')
        ->name('finite-crp.destroy');
});

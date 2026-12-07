<?php

use App\Http\Controllers\Currency\FxRevaluationController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:fx_revaluation,true')->group(function () {
    Route::get('fx-revaluations', [FxRevaluationController::class, 'index']);

    // `preview` harus didaftarkan sebelum `{fxRevaluation}` agar tidak tertangkap sebagai ULID.
    Route::post('fx-revaluations/preview', [FxRevaluationController::class, 'preview'])
        ->middleware('permission:fx_revaluation.create,true');
    Route::post('fx-revaluations', [FxRevaluationController::class, 'store'])
        ->middleware('permission:fx_revaluation.create,true');

    Route::get('fx-revaluations/{fxRevaluation}', [FxRevaluationController::class, 'show']);
    Route::delete('fx-revaluations/{fxRevaluation}', [FxRevaluationController::class, 'destroy'])
        ->middleware('permission:fx_revaluation.create,true');

    Route::post('fx-revaluations/{fxRevaluation}/post', [FxRevaluationController::class, 'post'])
        ->middleware('permission:fx_revaluation.post,true');
    Route::post('fx-revaluations/{fxRevaluation}/reverse', [FxRevaluationController::class, 'reverse'])
        ->middleware('permission:fx_revaluation.reverse,true');
});

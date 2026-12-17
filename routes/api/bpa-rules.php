<?php

use App\Http\Controllers\BpaRuleController;
use Illuminate\Support\Facades\Route;

// Visual BPA Rules (T8B-BPA2, #1641). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:bpa_rule,true')->group(function () {
    Route::get('bpa-rules', [BpaRuleController::class, 'index'])
        ->name('bpa-rules.index');

    Route::get('bpa-rules/catalog', [BpaRuleController::class, 'catalog'])
        ->name('bpa-rules.catalog');

    Route::post('bpa-rules', [BpaRuleController::class, 'store'])
        ->middleware('permission:bpa_rule.create,true')
        ->name('bpa-rules.store');

    Route::get('bpa-rules/{bpaRule}', [BpaRuleController::class, 'show'])
        ->name('bpa-rules.show');

    Route::put('bpa-rules/{bpaRule}', [BpaRuleController::class, 'update'])
        ->middleware('permission:bpa_rule.edit,true')
        ->name('bpa-rules.update');

    Route::delete('bpa-rules/{bpaRule}', [BpaRuleController::class, 'destroy'])
        ->middleware('permission:bpa_rule.delete,true')
        ->name('bpa-rules.destroy');

    Route::post('bpa-rules/{bpaRule}/dry-run', [BpaRuleController::class, 'dryRun'])
        ->middleware('permission:bpa_rule,true')
        ->name('bpa-rules.dry-run');

    Route::get('bpa-rules/{bpaRule}/executions', [BpaRuleController::class, 'executions'])
        ->name('bpa-rules.executions');
});

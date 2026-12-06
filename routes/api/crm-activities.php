<?php

use App\Http\Controllers\Crm\CrmActivityController;
use Illuminate\Support\Facades\Route;

// Aktivitas CRM (T2C-PR2, #999). Prefix kebab-case kanonik; parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:crm_activity,true')->group(function () {
    Route::get('crm-activities', [CrmActivityController::class, 'index']);
    Route::get('crm-activities/{activity}', [CrmActivityController::class, 'show']);

    Route::post('crm-activities', [CrmActivityController::class, 'store'])
        ->middleware('permission:crm_activity.create,true');
    Route::put('crm-activities/{activity}', [CrmActivityController::class, 'update'])
        ->middleware('permission:crm_activity.edit,true');
    Route::delete('crm-activities/{activity}', [CrmActivityController::class, 'destroy'])
        ->middleware('permission:crm_activity.delete,true');

    Route::post('crm-activities/{activity}/complete', [CrmActivityController::class, 'complete'])
        ->middleware('permission:crm_activity.edit,true');
});

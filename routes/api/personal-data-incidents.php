<?php

use App\Http\Controllers\PersonalDataIncidentController;
use Illuminate\Support\Facades\Route;

// Register insiden data pribadi (#2282). Lihat + PDF = `personal_data_incident`; catat/ubah/proses = `.create`;
// persetujuan penutupan dua orang = `.approve_close`.
Route::middleware('permission:personal_data_incident,true')->prefix('personal-data-incidents')->group(function () {
    Route::get('/', [PersonalDataIncidentController::class, 'index']);

    Route::middleware('permission:personal_data_incident.create,true')->group(function () {
        Route::post('/', [PersonalDataIncidentController::class, 'store']);
        Route::put('{personalDataIncident}', [PersonalDataIncidentController::class, 'update']);
        Route::delete('{personalDataIncident}', [PersonalDataIncidentController::class, 'destroy']);
        Route::post('{personalDataIncident}/assess', [PersonalDataIncidentController::class, 'assess']);
        Route::post('{personalDataIncident}/notify', [PersonalDataIncidentController::class, 'notify']);
        Route::post('{personalDataIncident}/request-close', [PersonalDataIncidentController::class, 'requestClose']);
    });

    Route::middleware('permission:personal_data_incident.approve_close,true')->group(function () {
        Route::post('{personalDataIncident}/approve-close', [PersonalDataIncidentController::class, 'approveClose']);
    });

    Route::get('{personalDataIncident}', [PersonalDataIncidentController::class, 'show']);
    Route::get('{personalDataIncident}/report-pdf', [PersonalDataIncidentController::class, 'reportPdf']);
});

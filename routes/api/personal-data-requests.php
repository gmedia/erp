<?php

use App\Http\Controllers\PersonalDataRequestController;
use Illuminate\Support\Facades\Route;

// Permintaan data pribadi (#2263). Lihat = `personal_data_request`; proses, termasuk mengunduh data subjek =
// `.process`; menyetujui dan melaksanakan penghapusan = `.approve_deletion`.
Route::middleware('permission:personal_data_request,true')->prefix('personal-data-requests')->group(function () {
    Route::get('/', [PersonalDataRequestController::class, 'index']);

    Route::middleware('permission:personal_data_request.process,true')->group(function () {
        Route::get('subjects', [PersonalDataRequestController::class, 'subjects']);
        Route::post('/', [PersonalDataRequestController::class, 'store']);
        Route::post('{personalDataRequest}/verify', [PersonalDataRequestController::class, 'verify']);
        Route::post('{personalDataRequest}/reject', [PersonalDataRequestController::class, 'reject']);
        Route::post('{personalDataRequest}/complete', [PersonalDataRequestController::class, 'complete']);
        Route::post('{personalDataRequest}/notify', [PersonalDataRequestController::class, 'notify']);
        Route::post('{personalDataRequest}/export', [PersonalDataRequestController::class, 'export']);
    });

    Route::middleware('permission:personal_data_request.approve_deletion,true')->group(function () {
        Route::post('{personalDataRequest}/approve', [PersonalDataRequestController::class, 'approve']);
        Route::post('{personalDataRequest}/execute', [PersonalDataRequestController::class, 'execute']);
    });

    Route::get('{personalDataRequest}', [PersonalDataRequestController::class, 'show']);
    Route::get('{personalDataRequest}/preview', [PersonalDataRequestController::class, 'preview']);
    Route::get('{personalDataRequest}/pdf', [PersonalDataRequestController::class, 'pdf']);
});

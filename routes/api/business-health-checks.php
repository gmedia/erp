<?php

use App\Http\Controllers\Reports\BusinessHealthCheckController;
use Illuminate\Support\Facades\Route;

// Business Health Check (BHC-PR6, #1225). Parameter rute memakai ULID (route key `ulid`).
Route::get('business-health-checks', [BusinessHealthCheckController::class, 'index'])
    ->middleware('permission:business_health_check.view,true');

Route::post('business-health-checks', [BusinessHealthCheckController::class, 'store'])
    ->middleware('permission:business_health_check.create,true');

Route::get('business-health-checks/{businessHealthCheck}', [BusinessHealthCheckController::class, 'show'])
    ->middleware('permission:business_health_check.view,true');

Route::get('business-health-checks/{businessHealthCheck}/pdf', [BusinessHealthCheckController::class, 'exportPdf'])
    ->middleware('permission:business_health_check.export,true');

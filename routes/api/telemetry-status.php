<?php

use App\Http\Controllers\TelemetryStatus\TelemetryStatusController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:system_health,true')->group(function () {
    Route::get('telemetry-status', TelemetryStatusController::class);
});

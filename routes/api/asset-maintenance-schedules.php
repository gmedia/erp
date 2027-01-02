<?php

use App\Http\Controllers\AssetMaintenanceScheduleController;
use Illuminate\Support\Facades\Route;

// Preventive asset maintenance schedules (#2293).
Route::middleware('permission:asset_maintenance_schedule,true')
    ->prefix('asset-maintenance-schedules')
    ->group(function () {
        Route::get('/', [AssetMaintenanceScheduleController::class, 'index']);
        Route::get('assets', [AssetMaintenanceScheduleController::class, 'assets']);
        Route::get('employees', [AssetMaintenanceScheduleController::class, 'employees']);
        Route::get('{schedule}', [AssetMaintenanceScheduleController::class, 'show']);

        Route::post('/', [AssetMaintenanceScheduleController::class, 'store'])
            ->middleware('permission:asset_maintenance_schedule.create,true');
        Route::put('{schedule}', [AssetMaintenanceScheduleController::class, 'update'])
            ->middleware('permission:asset_maintenance_schedule.edit,true');
        Route::delete('{schedule}', [AssetMaintenanceScheduleController::class, 'destroy'])
            ->middleware('permission:asset_maintenance_schedule.delete,true');
        Route::post('{schedule}/generate', [AssetMaintenanceScheduleController::class, 'generate'])
            ->middleware('permission:asset_maintenance_schedule.edit,true');
    });

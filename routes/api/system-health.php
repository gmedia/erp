<?php

use App\Http\Controllers\SystemHealthController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:system_health,true')->group(function () {
    Route::get('system-health', [SystemHealthController::class, 'index']);
    Route::post('system-health/run', [SystemHealthController::class, 'runNow'])
        ->middleware('throttle:10,1');

    Route::get('system-health/backups', [SystemHealthController::class, 'backups']);
    Route::get('system-health/readiness', [SystemHealthController::class, 'readiness']);
    Route::get('system-health/metrics', [SystemHealthController::class, 'metrics']);

    // ID arsip selalu hash 64 heksadesimal dan dicocokkan dengan daftar arsip;
    // tidak pernah dipakai sebagai path dari input pengguna.
    Route::get('system-health/backups/{id}/download', [SystemHealthController::class, 'downloadBackup'])
        ->where('id', '[a-f0-9]{64}')
        ->middleware('permission:system_health.backup_download,true');
});

<?php

use App\Http\Controllers\PermissionController;
use App\Http\Controllers\PermissionPresetController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:permission,true')->group(function () {
    Route::get('permissions', [PermissionController::class, 'index']);

    Route::get('permission-presets', [PermissionPresetController::class, 'index']);
    Route::get('permission-presets/{preset}', [PermissionPresetController::class, 'show']);

    // `permission` hanya membuka halaman; mengubah paket memakai izin yang sama dengan mengubah izin karyawan.
    Route::middleware('permission:user.edit,true')->group(function () {
        Route::post('permission-presets', [PermissionPresetController::class, 'store']);
        Route::put('permission-presets/{preset}', [PermissionPresetController::class, 'update']);
        Route::delete('permission-presets/{preset}', [PermissionPresetController::class, 'destroy']);
    });
});

// Izin sama dengan `POST employees/{employee}/permissions` (routes/api/employees.php).
Route::middleware(['permission:user,true', 'permission:user.edit,true'])->group(function () {
    Route::post('employees/{employee}/apply-permission-preset', [PermissionPresetController::class, 'apply']);
});

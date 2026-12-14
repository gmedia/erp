<?php

use App\Http\Controllers\Biometric\BiometricAttendanceLogController;
use App\Http\Controllers\Biometric\BiometricDeviceController;
use Illuminate\Support\Facades\Route;

// Absensi biometrik (T6D-PR7, #1397). Parameter route memakai `ulid` (Rule 10).

// Manajemen perangkat: baca = `biometric_device`; tulis = `biometric_device.{create|edit|delete}`.
Route::middleware('permission:biometric_device,true')->group(function () {
    Route::get('biometric-devices', [BiometricDeviceController::class, 'index']);
    Route::get('biometric-devices/{biometric_device}', [BiometricDeviceController::class, 'show']);
    Route::post('biometric-devices', [BiometricDeviceController::class, 'store'])->middleware('permission:biometric_device.create,true');
    Route::put('biometric-devices/{biometric_device}', [BiometricDeviceController::class, 'update'])->middleware('permission:biometric_device.edit,true');
    Route::delete('biometric-devices/{biometric_device}', [BiometricDeviceController::class, 'destroy'])->middleware('permission:biometric_device.delete,true');
});

Route::middleware('permission:biometric_log,true')->group(function () {
    Route::get('biometric-attendance-logs', [BiometricAttendanceLogController::class, 'index']);
});

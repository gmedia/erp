<?php

use App\Http\Controllers\Admin\AdminSettingController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:admin_setting,true')->group(function () {
    Route::get('admin-settings', [AdminSettingController::class, 'index']);
    Route::post('admin-settings', [AdminSettingController::class, 'update'])
        ->middleware('permission:admin_setting.edit,true');
    Route::put('admin-settings', [AdminSettingController::class, 'update'])
        ->middleware('permission:admin_setting.edit,true');
    Route::post('admin-settings/test-smtp', [AdminSettingController::class, 'testSmtp'])
        ->middleware('permission:admin_setting.edit,true');
    Route::post('admin-settings/test-assistant', [AdminSettingController::class, 'testAssistant'])
        ->middleware('permission:admin_setting.edit,true');
    Route::post('admin-settings/test-assistant-chat', [AdminSettingController::class, 'testAssistantChat'])
        ->middleware(['permission:admin_setting.edit,true', 'throttle:assistant']);
    Route::post('admin-settings/favicon', [AdminSettingController::class, 'uploadFavicon'])
        ->middleware('permission:admin_setting.edit,true');
    Route::delete('admin-settings/favicon', [AdminSettingController::class, 'resetFavicon'])
        ->middleware('permission:admin_setting.edit,true');
});

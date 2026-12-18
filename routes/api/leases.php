<?php

use App\Http\Controllers\Leases\LeaseContractController;
use Illuminate\Support\Facades\Route;

// Akuntansi Sewa PSAK 73 / IFRS 16 (T9A-PR7, #1682).
// Setiap rute non-GET wajib memakai middleware izin dengan flag strict.
Route::middleware('permission:lease,true')->group(function () {
    Route::get('leases', [LeaseContractController::class, 'index']);
    Route::get('leases/{leaseContract}', [LeaseContractController::class, 'show']);

    Route::middleware('permission:lease.create,true')->group(function () {
        Route::post('leases/preview', [LeaseContractController::class, 'preview']);
        Route::post('leases', [LeaseContractController::class, 'store']);
    });

    Route::middleware('permission:lease.edit,true')->group(function () {
        Route::match(['put', 'patch'], 'leases/{leaseContract}', [LeaseContractController::class, 'update']);
    });

    Route::middleware('permission:lease.delete,true')->group(function () {
        Route::delete('leases/{leaseContract}', [LeaseContractController::class, 'destroy']);
    });

    Route::middleware('permission:lease.post,true')->group(function () {
        Route::post('leases/{leaseContract}/commence', [LeaseContractController::class, 'commence']);
        Route::post('leases/{leaseContract}/schedules/{leaseSchedule}/post', [LeaseContractController::class, 'postSchedule']);
    });

    Route::middleware('permission:lease.remeasure,true')->group(function () {
        Route::post('leases/{leaseContract}/remeasure', [LeaseContractController::class, 'remeasure']);
    });
});

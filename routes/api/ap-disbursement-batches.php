<?php

use App\Http\Controllers\ApDisbursementBatchController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'permission:ap_disbursement_batches,true'])->group(function () {
    Route::post('ap-disbursement-batches', [ApDisbursementBatchController::class, 'store'])
        ->middleware('permission:ap_disbursement_batches.create,true');

    Route::get(
        'ap-disbursement-batches/{apDisbursementBatch}/download',
        [ApDisbursementBatchController::class, 'download']
    );

    Route::post(
        'ap-disbursement-batches/{apDisbursementBatch}/approve',
        [ApDisbursementBatchController::class, 'approve']
    )->middleware('permission:ap_disbursement_batches.approve,true');

    Route::post(
        'ap-disbursement-batches/{apDisbursementBatch}/export',
        [ApDisbursementBatchController::class, 'export']
    )->middleware('permission:ap_disbursement_batches.export,true');

    Route::post(
        'ap-disbursement-batches/{apDisbursementBatch}/cancel',
        [ApDisbursementBatchController::class, 'cancel']
    )->middleware('permission:ap_disbursement_batches.cancel,true');
});

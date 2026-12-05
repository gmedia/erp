<?php

use App\Http\Controllers\Tax\TaxGroupController;
use App\Http\Controllers\Tax\TaxRuleController;
use Illuminate\Support\Facades\Route;

// Master pajak (T1A-PR2). Semua mutasi wajib izin granular; persetujuan U6 wajib tax_master.approve_u6.
Route::middleware('permission:tax_master,true')->group(function () {
    Route::get('tax-groups', [TaxGroupController::class, 'index']);
    Route::get('tax-groups/{tax_group}', [TaxGroupController::class, 'show']);
    Route::post('tax-groups', [TaxGroupController::class, 'store'])
        ->middleware('permission:tax_master.create,true');
    Route::put('tax-groups/{tax_group}', [TaxGroupController::class, 'update'])
        ->middleware('permission:tax_master.edit,true');
    Route::delete('tax-groups/{tax_group}', [TaxGroupController::class, 'destroy'])
        ->middleware('permission:tax_master.delete,true');

    Route::get('tax-rules', [TaxRuleController::class, 'index']);
    Route::get('tax-rules/{tax_rule}', [TaxRuleController::class, 'show']);
    Route::post('tax-rules', [TaxRuleController::class, 'store'])
        ->middleware('permission:tax_master.create,true');
    Route::put('tax-rules/{tax_rule}', [TaxRuleController::class, 'update'])
        ->middleware('permission:tax_master.edit,true');
    Route::delete('tax-rules/{tax_rule}', [TaxRuleController::class, 'destroy'])
        ->middleware('permission:tax_master.delete,true');
    Route::post('tax-rules/{tax_rule}/approve-u6', [TaxRuleController::class, 'approveU6'])
        ->middleware('permission:tax_master.approve_u6,true');
});

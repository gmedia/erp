<?php

use App\Http\Controllers\FieldSales\FieldSalesVisitController;
use Illuminate\Support\Facades\Route;

// Kunjungan Field Sales (T6C-FS-PR2, #1457). URL publik memakai ULID (`{visit}`).
Route::middleware('permission:field_sales_visit,true')->group(function () {
    Route::get('field-sales/visits', [FieldSalesVisitController::class, 'index']);
    Route::get('field-sales/visits/{visit}', [FieldSalesVisitController::class, 'show']);

    Route::post('field-sales/visits', [FieldSalesVisitController::class, 'store'])
        ->middleware('permission:field_sales_visit.create,true');
    Route::patch('field-sales/visits/{visit}', [FieldSalesVisitController::class, 'update'])
        ->middleware('permission:field_sales_visit.edit,true');
    Route::post('field-sales/visits/{visit}/photos', [FieldSalesVisitController::class, 'attachPhoto'])
        ->middleware('permission:field_sales_visit.edit,true');
});

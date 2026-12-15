<?php

use App\Http\Controllers\FieldSales\FieldSalesVisitController;
use Illuminate\Support\Facades\Route;

// Kunjungan Field Sales (T6C-FS-PR2, #1457). URL publik memakai ULID (`{visit}`).
// T5C2-PR2b (#1381): mutasi tulis dibungkus idempotensi (opt-in via Idempotency-Key) agar
// replay antrean offline tidak membuat kunjungan/foto ganda atau menjalankan aksi dua kali.
Route::middleware('permission:field_sales_visit,true')->group(function () {
    Route::get('field-sales/visits', [FieldSalesVisitController::class, 'index']);
    Route::get('field-sales/visits/{visit}', [FieldSalesVisitController::class, 'show']);

    Route::post('field-sales/visits', [FieldSalesVisitController::class, 'store'])
        ->middleware(['permission:field_sales_visit.create,true', 'idempotent']);
    Route::patch('field-sales/visits/{visit}', [FieldSalesVisitController::class, 'update'])
        ->middleware(['permission:field_sales_visit.edit,true', 'idempotent']);
    Route::post('field-sales/visits/{visit}/photos', [FieldSalesVisitController::class, 'attachPhoto'])
        ->middleware(['permission:field_sales_visit.edit,true', 'idempotent']);
});

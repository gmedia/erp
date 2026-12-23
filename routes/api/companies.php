<?php

use App\Http\Controllers\CompanyController;
use Illuminate\Support\Facades\Route;

// Pilihan perusahaan untuk form lintas perusahaan (#1944): hanya id, kode, dan nama. Harus sebelum `{company}`.
Route::get('companies/options', [CompanyController::class, 'options'])
    ->middleware('permission-any:view_all_companies,intercompany_transaction');

// Master perusahaan / entitas hukum (T4D-PR1, #1069). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:company,true')->group(function () {
    Route::get('companies', [CompanyController::class, 'index']);

    Route::get('companies/{company}', [CompanyController::class, 'show']);

    Route::post('companies', [CompanyController::class, 'store'])
        ->middleware('permission:company.create,true');

    Route::put('companies/{company}', [CompanyController::class, 'update'])
        ->middleware('permission:company.edit,true');

    Route::delete('companies/{company}', [CompanyController::class, 'destroy'])
        ->middleware('permission:company.delete,true');
});

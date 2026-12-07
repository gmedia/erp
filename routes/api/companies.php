<?php

use App\Http\Controllers\CompanyController;
use Illuminate\Support\Facades\Route;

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

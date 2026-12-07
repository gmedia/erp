<?php

use App\Http\Controllers\HrProfileController;
use Illuminate\Support\Facades\Route;

// Profil HR karyawan (T3A-PR1, #1035). PII default masked; `?reveal=1` butuh hr_payroll.view_sensitive.
Route::middleware('permission-any:employee,hr_payroll')->group(function () {
    Route::get('employees/{employee}/hr-profile', [HrProfileController::class, 'show']);
});

Route::middleware('permission-any:employee.edit,hr_payroll.edit')->group(function () {
    Route::put('employees/{employee}/hr-profile', [HrProfileController::class, 'update']);
});

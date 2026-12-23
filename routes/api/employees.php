<?php

use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:employee,true')->group(function () {
    Route::get('employees', [EmployeeController::class, 'index']);

    // Pilihan karyawan untuk form lintas cabang (#1941): hanya id, NIK, dan nama. Harus sebelum `{employee}`.
    Route::get('employees/options', [EmployeeController::class, 'options']);

    Route::get('employees/{employee}', [EmployeeController::class, 'show']);

    Route::post('employees', [EmployeeController::class, 'store'])
        ->middleware('permission:employee.create,true');

    Route::put('employees/{employee}', [EmployeeController::class, 'update'])
        ->middleware('permission:employee.edit,true');

    Route::delete('employees/{employee}', [EmployeeController::class, 'destroy'])
        ->middleware('permission:employee.delete,true');
    Route::post('employees/export', [EmployeeController::class, 'export']);
    Route::post('employees/import', [EmployeeController::class, 'import'])
        ->middleware('permission:employee.create,true');
    Route::post('employees/import/structure-check', [EmployeeController::class, 'checkImportStructure'])
        ->middleware(['permission:employee.create,true', 'throttle:10,1']);
});

Route::middleware('permission:user,true')->group(function () {
    Route::get('employees/{employee}/permissions', [EmployeeController::class, 'permissions']);
    Route::post('employees/{employee}/permissions', [EmployeeController::class, 'syncPermissions'])
        ->middleware('permission:user.edit,true');
    Route::get('employees/{employee}/user', [UserController::class, 'getUserByEmployee']);
    Route::post('employees/{employee}/user', [UserController::class, 'updateUser'])
        ->middleware('permission:user.edit,true');
});

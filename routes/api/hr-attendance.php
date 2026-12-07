<?php

use App\Http\Controllers\Hr\AttendanceRecordController;
use App\Http\Controllers\Hr\EssAttendanceController;
use App\Http\Controllers\Hr\PublicHolidayController;
use App\Http\Controllers\Hr\WorkShiftController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:hr_attendance,true')->group(function () {
    Route::get('work-shifts', [WorkShiftController::class, 'index']);
    Route::get('work-shifts/{work_shift}', [WorkShiftController::class, 'show']);
    Route::post('work-shifts', [WorkShiftController::class, 'store'])
        ->middleware('permission:hr_attendance.create,true');
    Route::put('work-shifts/{work_shift}', [WorkShiftController::class, 'update'])
        ->middleware('permission:hr_attendance.edit,true');
    Route::delete('work-shifts/{work_shift}', [WorkShiftController::class, 'destroy'])
        ->middleware('permission:hr_attendance.delete,true');

    Route::get('public-holidays', [PublicHolidayController::class, 'index']);
    Route::get('public-holidays/{public_holiday}', [PublicHolidayController::class, 'show']);
    Route::post('public-holidays', [PublicHolidayController::class, 'store'])
        ->middleware('permission:hr_attendance.create,true');
    Route::put('public-holidays/{public_holiday}', [PublicHolidayController::class, 'update'])
        ->middleware('permission:hr_attendance.edit,true');
    Route::delete('public-holidays/{public_holiday}', [PublicHolidayController::class, 'destroy'])
        ->middleware('permission:hr_attendance.delete,true');

    // Rute statis didaftarkan sebelum {attendance_record} agar tidak tertangkap binding.
    Route::get('attendance-records/monthly-summary', [AttendanceRecordController::class, 'monthlySummary']);
    Route::post('attendance-records/bulk', [AttendanceRecordController::class, 'bulkStore'])
        ->middleware('permission:hr_attendance.create,true');

    Route::get('attendance-records', [AttendanceRecordController::class, 'index']);
    Route::get('attendance-records/{attendance_record}', [AttendanceRecordController::class, 'show']);
    Route::post('attendance-records', [AttendanceRecordController::class, 'store'])
        ->middleware('permission:hr_attendance.create,true');
    Route::put('attendance-records/{attendance_record}', [AttendanceRecordController::class, 'update'])
        ->middleware('permission:hr_attendance.edit,true');
    Route::delete('attendance-records/{attendance_record}', [AttendanceRecordController::class, 'destroy'])
        ->middleware('permission:hr_attendance.delete,true');
});

Route::middleware('permission:ess,true')->prefix('ess/attendance')->group(function () {
    Route::get('/', [EssAttendanceController::class, 'index']);
    Route::post('clock-in', [EssAttendanceController::class, 'clockIn']);
    Route::post('clock-out', [EssAttendanceController::class, 'clockOut']);
});

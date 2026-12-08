<?php

use App\Http\Controllers\Projects\EssProjectLookupController;
use App\Http\Controllers\Projects\EssProjectTimesheetController;
use App\Http\Controllers\Projects\ProjectBillingController;
use App\Http\Controllers\Projects\ProjectController;
use App\Http\Controllers\Projects\ProjectMemberController;
use App\Http\Controllers\Projects\ProjectMilestoneController;
use App\Http\Controllers\Projects\ProjectProfitabilityController;
use App\Http\Controllers\Projects\ProjectRevenueRecognitionController;
use App\Http\Controllers\Projects\ProjectTaskController;
use App\Http\Controllers\Projects\ProjectTimesheetController;
use Illuminate\Support\Facades\Route;

// Proyek, WBS, anggota, dan milestone (T4C-PR1, #1073). Parameter proyek/tugas/milestone memakai ULID.
Route::middleware('permission:project,true')->group(function () {
    Route::get('projects', [ProjectController::class, 'index']);
    Route::get('projects/{project}', [ProjectController::class, 'show']);
    Route::get('projects/{project}/tasks', [ProjectTaskController::class, 'index']);
    Route::get('projects/{project}/tasks/{task}', [ProjectTaskController::class, 'show']);
    Route::get('projects/{project}/members', [ProjectMemberController::class, 'index']);
    Route::get('projects/{project}/members/{member}', [ProjectMemberController::class, 'show']);
    Route::get('projects/{project}/milestones', [ProjectMilestoneController::class, 'index']);
    Route::get('projects/{project}/milestones/{milestone}', [ProjectMilestoneController::class, 'show']);
    // Posisi kontrak PSAK 72 (T4C-PR3b, #1113): penagihan vs pengakuan kumulatif, saldo 11410/21310.
    Route::get('projects/{project}/contract-position', [ProjectBillingController::class, 'position']);
    Route::get('projects/{project}/revenue-recognitions', [ProjectRevenueRecognitionController::class, 'index']);
    Route::get('projects/{project}/revenue-recognitions/{recognition}', [ProjectRevenueRecognitionController::class, 'show']);

    // Item layak tagih untuk wizard penagihan (T4C-PR6, #1120); izin sama dengan aksi tagih.
    Route::get('projects/{project}/billable-items', [ProjectBillingController::class, 'billableItems'])
        ->middleware('permission:project.bill,true');
    // Penagihan T&M / milestone -> CustomerInvoice draft (T4C-PR3b, #1113).
    Route::post('projects/{project}/bill', [ProjectBillingController::class, 'bill'])
        ->middleware('permission:project.bill,true');
    // Pengakuan pendapatan PSAK 72 cost-to-cost (T4C-PR3b, #1113).
    Route::post('projects/{project}/revenue-recognitions', [ProjectRevenueRecognitionController::class, 'store'])
        ->middleware('permission:project.recognize_revenue,true');

    Route::middleware('permission:project.create,true')->group(function () {
        Route::post('projects', [ProjectController::class, 'store']);
        Route::post('projects/{project}/tasks', [ProjectTaskController::class, 'store']);
        Route::post('projects/{project}/members', [ProjectMemberController::class, 'store']);
        Route::post('projects/{project}/milestones', [ProjectMilestoneController::class, 'store']);
    });

    Route::middleware('permission:project.edit,true')->group(function () {
        Route::put('projects/{project}', [ProjectController::class, 'update']);
        Route::put('projects/{project}/tasks/{task}', [ProjectTaskController::class, 'update']);
        Route::put('projects/{project}/members/{member}', [ProjectMemberController::class, 'update']);
        Route::put('projects/{project}/milestones/{milestone}', [ProjectMilestoneController::class, 'update']);
    });

    Route::middleware('permission:project.delete,true')->group(function () {
        Route::delete('projects/{project}', [ProjectController::class, 'destroy']);
        Route::delete('projects/{project}/tasks/{task}', [ProjectTaskController::class, 'destroy']);
        Route::delete('projects/{project}/members/{member}', [ProjectMemberController::class, 'destroy']);
        Route::delete('projects/{project}/milestones/{milestone}', [ProjectMilestoneController::class, 'destroy']);
    });
});

// Timesheet proyek mingguan (T4C-PR2, #1083). Parameter timesheet memakai ULID.
// Self-service (ESS) didaftarkan lebih dulu: hanya timesheet milik karyawan yang login; lintas kepemilikan -> 404.
Route::middleware('permission:ess,true')->prefix('ess')->group(function () {
    Route::get('projects', [EssProjectLookupController::class, 'projects']);
    Route::get('projects/{project}/tasks', [EssProjectLookupController::class, 'tasks']);
    Route::get('timesheets', [EssProjectTimesheetController::class, 'index']);
    Route::post('timesheets', [EssProjectTimesheetController::class, 'store']);
    Route::get('timesheets/{projectTimesheet}', [EssProjectTimesheetController::class, 'show']);
    Route::put('timesheets/{projectTimesheet}', [EssProjectTimesheetController::class, 'update']);
    Route::delete('timesheets/{projectTimesheet}', [EssProjectTimesheetController::class, 'destroy']);
    Route::post('timesheets/{projectTimesheet}/submit', [EssProjectTimesheetController::class, 'submit']);
});

Route::middleware('permission:project_timesheet,true')->group(function () {
    Route::get('project-timesheets', [ProjectTimesheetController::class, 'index']);
    Route::get('project-timesheets/{projectTimesheet}', [ProjectTimesheetController::class, 'show']);

    Route::middleware('permission:project_timesheet.create,true')->group(function () {
        Route::post('project-timesheets', [ProjectTimesheetController::class, 'store']);
        Route::post('project-timesheets/{projectTimesheet}/submit', [ProjectTimesheetController::class, 'submit']);
    });

    Route::put('project-timesheets/{projectTimesheet}', [ProjectTimesheetController::class, 'update'])
        ->middleware('permission:project_timesheet.edit,true');
    Route::delete('project-timesheets/{projectTimesheet}', [ProjectTimesheetController::class, 'destroy'])
        ->middleware('permission:project_timesheet.delete,true');
    // Serapan biaya tenaga kerja ke biaya langsung proyek (T4C-PR3a, #1105): reklasifikasi 52100 -> 51300.
    Route::post('project-timesheets/{projectTimesheet}/absorb-labor', [ProjectTimesheetController::class, 'absorbLabor'])
        ->middleware('permission:project_timesheet.edit,true');

    Route::middleware('permission:project_timesheet.approve,true')->group(function () {
        Route::post('project-timesheets/{projectTimesheet}/approve', [ProjectTimesheetController::class, 'approve']);
        Route::post('project-timesheets/{projectTimesheet}/reject', [ProjectTimesheetController::class, 'reject']);
    });
});

// Laporan profitabilitas proyek (T4C-PR3a, #1105). Izin leaf `project_profitability_report`.
Route::get('reports/project-profitability', [ProjectProfitabilityController::class, 'index'])
    ->middleware('permission:project_profitability_report,true');
Route::post('reports/project-profitability/export', [ProjectProfitabilityController::class, 'export'])
    ->middleware('permission:project_profitability_report,true');
Route::get('projects/{project}/profitability', [ProjectProfitabilityController::class, 'show'])
    ->middleware('permission:project_profitability_report,true');

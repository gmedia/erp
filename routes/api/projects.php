<?php

use App\Http\Controllers\Projects\ProjectController;
use App\Http\Controllers\Projects\ProjectMemberController;
use App\Http\Controllers\Projects\ProjectMilestoneController;
use App\Http\Controllers\Projects\ProjectTaskController;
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

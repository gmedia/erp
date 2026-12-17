<?php

use App\Http\Controllers\DataMigration\MigrationBatchController;
use Illuminate\Support\Facades\Route;

// Guided cutover migrasi data (T7A-PR2, #1588). URL publik batch memakai ULID.
// Berkas spreadsheet hanya lewat token chunk upload (`migration_cutover_spreadsheet`).
Route::middleware('permission:data_migration,true')->group(function () {
    Route::get('data-migration/presets', [MigrationBatchController::class, 'presets']);
    Route::get('data-migration/batches', [MigrationBatchController::class, 'index']);
    Route::get('data-migration/batches/{migrationBatch}', [MigrationBatchController::class, 'show']);
    Route::get('data-migration/batches/{migrationBatch}/rows', [MigrationBatchController::class, 'rows']);

    Route::post('data-migration/batches', [MigrationBatchController::class, 'store'])
        ->middleware('permission:data_migration.create,true');
    Route::post('data-migration/batches/{migrationBatch}/stage', [MigrationBatchController::class, 'stage'])
        ->middleware('permission:data_migration.create,true');
    Route::post('data-migration/batches/{migrationBatch}/dry-run', [MigrationBatchController::class, 'dryRun'])
        ->middleware('permission:data_migration.create,true');
    Route::post('data-migration/reconcile-dry-run', [MigrationBatchController::class, 'reconcileDryRun'])
        ->middleware('permission:data_migration.create,true');
});

<?php

use App\Http\Controllers\CustomFields\CustomFieldDefinitionController;
use App\Http\Controllers\CustomFields\CustomFieldValueController;
use Illuminate\Support\Facades\Route;

// Definisi field kustom (T6A-PR1, #1413). Parameter route memakai `ulid` (Rule 10).
// Baca = `custom_field`; tulis = `custom_field.definition.{create|edit|delete}`.
Route::middleware('permission:custom_field,true')->group(function () {
    Route::get('custom-field-definitions', [CustomFieldDefinitionController::class, 'index']);
    // Ekspor/impor (T6A-PR7, #1419) didaftarkan SEBELUM `{custom_field}` agar segmen statis tidak dibaca sebagai ULID.
    Route::get('custom-field-definitions/export', [CustomFieldDefinitionController::class, 'export']);
    Route::post('custom-field-definitions/import', [CustomFieldDefinitionController::class, 'import'])
        ->middleware('permission:custom_field.definition.create,true');
    Route::get('custom-field-definitions/{custom_field}', [CustomFieldDefinitionController::class, 'show']);
    Route::post('custom-field-definitions', [CustomFieldDefinitionController::class, 'store'])
        ->middleware('permission:custom_field.definition.create,true');
    Route::put('custom-field-definitions/{custom_field}', [CustomFieldDefinitionController::class, 'update'])
        ->middleware('permission:custom_field.definition.edit,true');
    Route::delete('custom-field-definitions/{custom_field}', [CustomFieldDefinitionController::class, 'destroy'])
        ->middleware('permission:custom_field.definition.delete,true');
});

// Nilai field kustom per record (T6A-PR3, #1415). Baca = `custom_field.value.view`; tulis = `custom_field.value.edit`.
// Route entity memakai string whitelist (bukan nama tabel); record dicek perusahaan + cabang di controller.
Route::middleware('permission:custom_field.value.view,true')->group(function () {
    Route::get('custom-field-values/export', [CustomFieldValueController::class, 'export']);
    Route::get('custom-field-values/{entity}/{entityId}', [CustomFieldValueController::class, 'show'])
        ->whereNumber('entityId');
    Route::get('custom-field-definitions/{custom_field}/values', [CustomFieldValueController::class, 'indexByDefinition']);
});

Route::post('custom-field-values/import', [CustomFieldValueController::class, 'import'])
    ->middleware('permission:custom_field.value.edit,true');

Route::put('custom-field-values/{entity}/{entityId}', [CustomFieldValueController::class, 'update'])
    ->whereNumber('entityId')
    ->middleware('permission:custom_field.value.edit,true');

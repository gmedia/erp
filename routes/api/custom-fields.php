<?php

use App\Http\Controllers\CustomFields\CustomFieldDefinitionController;
use Illuminate\Support\Facades\Route;

// Definisi field kustom (T6A-PR1, #1413). Parameter route memakai `ulid` (Rule 10).
// Baca = `custom_field`; tulis = `custom_field.definition.{create|edit|delete}`.
Route::middleware('permission:custom_field,true')->group(function () {
    Route::get('custom-field-definitions', [CustomFieldDefinitionController::class, 'index']);
    Route::get('custom-field-definitions/{custom_field}', [CustomFieldDefinitionController::class, 'show']);
    Route::post('custom-field-definitions', [CustomFieldDefinitionController::class, 'store'])
        ->middleware('permission:custom_field.definition.create,true');
    Route::put('custom-field-definitions/{custom_field}', [CustomFieldDefinitionController::class, 'update'])
        ->middleware('permission:custom_field.definition.edit,true');
    Route::delete('custom-field-definitions/{custom_field}', [CustomFieldDefinitionController::class, 'destroy'])
        ->middleware('permission:custom_field.definition.delete,true');
});

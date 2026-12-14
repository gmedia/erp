<?php

namespace App\Http\Requests\CustomFields;

use App\Http\Requests\ImportSpreadsheetUploadRequest;

/**
 * Impor nilai field kustom (T6A-PR7, #1419). Berkas hanya lewat token chunk upload (`upload_id`).
 */
class ImportCustomFieldValuesRequest extends ImportSpreadsheetUploadRequest
{
    // Intentionally empty. Behavior is inherited from the base class.
}

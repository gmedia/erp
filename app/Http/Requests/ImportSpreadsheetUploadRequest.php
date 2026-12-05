<?php

namespace App\Http\Requests;

use App\Support\Uploads\UploadTokenRule;

/**
 * Validasi impor spreadsheet (#847).
 *
 * Berkas hanya diterima lewat token chunk upload (`upload_id`, purpose import_spreadsheet)
 * yang diperiksa UploadTokenRule. Jalur multipart `file` langsung sudah dihapus (U5 PR 4).
 */
abstract class ImportSpreadsheetUploadRequest extends AuthorizedFormRequest
{
    /** Purpose di config/uploads.php. */
    public const UPLOAD_PURPOSE = 'import_spreadsheet';

    public function rules(): array
    {
        return [
            'upload_id' => ['required', 'string', new UploadTokenRule(self::UPLOAD_PURPOSE)],
        ];
    }
}

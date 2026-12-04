<?php

namespace App\Http\Requests;

use App\Support\Uploads\UploadTokenRule;
use Illuminate\Validation\Validator;

/**
 * Validasi impor spreadsheet (#847, U5 PR 1 — aditif).
 *
 * Klien boleh mengirim salah satu dari dua sumber, tepat satu:
 * - `file`: multipart lama, aturan identik dengan ImportFileRequest.
 * - `upload_id`: token chunk upload (purpose import_spreadsheet), diperiksa UploadTokenRule.
 *
 * Mengirim keduanya, atau tidak mengirim keduanya, menghasilkan 422.
 */
abstract class ImportSpreadsheetUploadRequest extends AuthorizedFormRequest
{
    /** Purpose di config/uploads.php. */
    public const UPLOAD_PURPOSE = 'import_spreadsheet';

    /** Aturan multipart lama, tidak diubah (sumber: ImportFileRequest). */
    private const FILE_RULES = ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240'];

    public function rules(): array
    {
        // Tanpa upload_id: persis aturan multipart lama.
        if (! $this->filled('upload_id')) {
            return ['file' => self::FILE_RULES];
        }

        // Dengan upload_id: file tidak wajib, tetapi bila ikut terkirim after() menolaknya.
        return [
            'file' => ['nullable', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240'],
            'upload_id' => ['required', 'string', new UploadTokenRule(self::UPLOAD_PURPOSE)],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->hasFile('file') && $this->filled('upload_id')) {
                    $validator->errors()->add('upload_id', __('upload.import_one_source'));
                }
            },
        ];
    }
}

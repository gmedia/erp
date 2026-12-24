<?php

namespace App\Http\Requests\Accounts;

use App\Http\Requests\ImportSpreadsheetUploadRequest;

class ImportAccountRequest extends ImportSpreadsheetUploadRequest
{
    /**
     * Versi COA wajib disebut, seperti formulir akun: beberapa versi bisa aktif bersamaan, jadi tidak boleh ditebak.
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'coa_version_id' => ['required', 'integer', 'exists:coa_versions,id'],
        ];
    }
}

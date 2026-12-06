<?php

namespace App\Http\Requests\Tax;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Jejak persetujuan konsultan pajak untuk template ekspor Coretax (gerbang U6, blueprint §2 #4).
 * Hanya field jejak ini yang diterima; kolom lain template tidak bisa diubah lewat endpoint ini.
 */
class ApproveCoretaxExportTemplateU6Request extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'consultant_approved_by_name' => ['required', 'string', 'max:150'],
            'consultant_license_ref' => ['required', 'string', 'max:100'],
            'u6_verification_notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}

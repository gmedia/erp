<?php

namespace App\Http\Requests\AssetMovements;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadTokenRule;

abstract class AbstractAssetMovementRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'document_upload_id' => __('asset_movements.attribute.document'),
        ];
    }

    /**
     * Dokumen dikirim sebagai token chunk upload (#834, U2), bukan berkas multipart.
     * Token dipindah ke folder permanen di dalam transaksi penyimpanan movement.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function baseRules(): array
    {
        return [
            'moved_at' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'document_upload_id' => ['nullable', 'string', new UploadTokenRule('asset_movement_document')],
        ];
    }
}

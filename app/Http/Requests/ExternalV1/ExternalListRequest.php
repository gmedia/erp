<?php

namespace App\Http\Requests\ExternalV1;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Parameter query daftar API eksternal v1 (T7B1-PR1, #1579).
 *
 * Aturan sengaja longgar (tanpa min/max) agar perilaku runtime lama tetap: controller tetap
 * meng-clamp `per_page` ke 1..100 dan mengabaikan filter kosong. Tipe di sini dipakai Scramble
 * untuk mendokumentasikan parameter query tiap endpoint; endpoint memakai `#[IgnoreParam]`
 * untuk menyembunyikan parameter yang tidak relevan.
 *
 * @ignoreSchema
 */
class ExternalListRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', 'nullable', 'string'],
            'per_page' => ['sometimes', 'nullable', 'integer'],
            'product_code' => ['sometimes', 'nullable', 'string'],
            'warehouse_code' => ['sometimes', 'nullable', 'string'],
        ];
    }
}

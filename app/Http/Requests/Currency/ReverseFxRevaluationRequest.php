<?php

namespace App\Http\Requests\Currency;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi opsional `reverse_date` untuk pembalikan manual revaluasi (T2A-PR5, #1031).
 * Nilai non-string (array, bool, angka) dan tanggal tidak valid ditolak 422 sebelum menyentuh jurnal.
 */
class ReverseFxRevaluationRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reverse_date' => ['bail', 'nullable', SaveFxRevaluationRequest::dateRule()],
        ];
    }
}

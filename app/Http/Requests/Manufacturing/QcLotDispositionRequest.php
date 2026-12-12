<?php

namespace App\Http\Requests\Manufacturing;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Manufacturing\Concerns\ScopesQcPayload;
use App\Models\ProductLot;

/**
 * Validasi disposisi status lot (T6B-PR4, #1335).
 *
 * Reason wajib 5..500 karakter agar riwayat audit bermakna. Record lot milik cabang lain
 * ditolak 404 di `authorize()` SEBELUM validasi (anti-IDOR).
 */
class QcLotDispositionRequest extends AuthorizedFormRequest
{
    use ScopesQcPayload;

    public function authorize(): bool
    {
        $lot = $this->route('productLot');

        if ($lot instanceof ProductLot) {
            $this->assertBranchAccessible((int) $lot->branch_id);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isMethodSafe()) {
            return [
                'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            ];
        }

        return [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}

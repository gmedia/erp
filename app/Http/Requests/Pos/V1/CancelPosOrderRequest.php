<?php

namespace App\Http\Requests\Pos\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Pembatalan / void pesanan POS (T6C-POS-PR9, #1260). Kredensial supervisor opsional di level
 * validasi karena `open_bill` tidak membutuhkannya; controller menolak `403` bila pesanan
 * `completed` dikirim tanpa supervisor yang sah.
 */
class CancelPosOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'supervisor_email' => ['nullable', 'email', 'max:255'],
            'supervisor_password' => ['nullable', 'string', 'max:255'],
        ];
    }
}

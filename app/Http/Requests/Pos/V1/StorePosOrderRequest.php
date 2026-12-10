<?php

namespace App\Http\Requests\Pos\V1;

use App\Http\Middleware\EnsurePosTerminalContext;
use App\Http\Requests\Pos\V1\Concerns\HasPosOrderRules;
use App\Http\Requests\Pos\V1\Concerns\HasPosPaymentRules;
use App\Models\PosOrder;
use App\Models\PosTerminal;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi checkout online / open bill POS native (T6C-POS-PR7, #1256).
 */
class StorePosOrderRequest extends FormRequest
{
    use HasPosOrderRules, HasPosPaymentRules;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Retry jaringan dengan kunci idempoten yang sudah tercatat tidak boleh gagal karena token
        // bukti sudah terpakai; aksi akan mengembalikan pesanan pemenang tanpa menulis ulang apa pun.
        return array_merge($this->posOrderFieldsRules(), $this->posOrderItemRules(), $this->posPaymentRules(
            required: false,
            validateUploadTokens: ! $this->isIdempotentRetry(),
        ), [
            'client_idempotency_key' => ['required', 'bail', 'regex:/\A[A-Za-z0-9._:-]{8,100}\z/'],
            'client_ref_id' => ['nullable', 'string', 'max:100'],
            'mode' => ['nullable', 'in:checkout,open_bill'],
            'transacted_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'initiate_only' => ['nullable', 'boolean'],
        ]);
    }

    private function isIdempotentRetry(): bool
    {
        $terminal = $this->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);
        $key = $this->input('client_idempotency_key');

        return $terminal instanceof PosTerminal
            && is_string($key)
            && $key !== ''
            && PosOrder::query()
                ->where('company_id', $terminal->company_id)
                ->where('client_idempotency_key', $key)
                ->exists();
    }
}

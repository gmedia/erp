<?php

namespace App\Http\Requests\Pos\V1\Concerns;

use App\Models\PosPayment;
use App\Support\Uploads\UploadTokenRule;

/**
 * Aturan validasi bersama pembayaran POS native (T6C-POS-PR7, #1256): nominal desimal ketat, metode
 * kanonis, dan token bukti bayar `pos_payment_proof` (UploadTokenRule) sebelum promosi berkas.
 */
trait HasPosPaymentRules
{
    /**
     * @return list<string>
     */
    private static function posPaymentMethods(): array
    {
        return [
            PosPayment::METHOD_CASH,
            PosPayment::METHOD_QRIS_DYNAMIC,
            PosPayment::METHOD_QRIS_STATIC,
            PosPayment::METHOD_CARD_EDC,
            PosPayment::METHOD_BANK_TRANSFER,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function posPaymentRules(bool $required = true, bool $validateUploadTokens = true): array
    {
        return [
            'payments' => $required
                ? ['required', 'array', 'min:1', 'max:10']
                : ['nullable', 'array', 'max:10'],
            'payments.*.method' => ['required', 'in:' . implode(',', self::posPaymentMethods())],
            'payments.*.amount' => ['required', 'regex:/\A\d{1,13}(\.\d{1,2})?\z/'],
            'payments.*.mdr_fee_amount' => ['nullable', 'regex:/\A\d{1,13}(\.\d{1,2})?\z/'],
            'payments.*.channel_code' => ['nullable', 'string', 'max:32'],
            'payments.*.external_reference' => ['nullable', 'string', 'max:191'],
            'payments.*.defer_proof_upload' => ['nullable', 'boolean'],
            'payments.*.upload_id' => $validateUploadTokens
                ? ['bail', 'nullable', 'string', 'max:64', 'distinct', new UploadTokenRule('pos_payment_proof')]
                : ['bail', 'nullable', 'string', 'max:64', 'distinct'],
        ];
    }
}

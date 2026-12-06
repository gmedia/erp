<?php

namespace App\Http\Requests\Concerns;

use App\Models\Currency;
use Closure;
use Illuminate\Validation\Validator;

/**
 * Validasi snapshot kurs komersial (PSAK 10) pada dokumen valas (T2A-PR4, #1020).
 *
 * Dipakai bersama oleh CustomerInvoice, SupplierBill, CreditNote, ArReceipt, dan ApPayment.
 * Format mengikuti DocumentFxCalculator::PLAIN_RATE_PATTERN (plain decimal positif, maks 6 desimal).
 */
trait ValidatesDocumentExchangeRate
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function documentExchangeRateRules(): array
    {
        return [
            'exchange_rate' => [
                'sometimes',
                'nullable',
                'string',
                'regex:/\A\d{1,12}(\.\d{1,6})?\z/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value !== null && bccomp((string) $value, '0', 6) <= 0) {
                        $fail(__('fx.rate_invalid'));
                    }
                },
            ],
        ];
    }

    /**
     * Kurs IDR wajib 1. Dipanggil dari withValidator() setelah rules dasar lulus.
     */
    protected function validateDocumentExchangeRate(Validator $validator): void
    {
        if ($validator->errors()->has('exchange_rate') || ! $this->has('exchange_rate')) {
            return;
        }

        $rate = $this->input('exchange_rate');
        $currency = strtoupper(trim((string) $this->input('currency', '')));

        if ($rate === null || $currency !== Currency::BASE_IDR) {
            return;
        }

        if (bccomp((string) $rate, '1', 6) !== 0) {
            $validator->errors()->add('exchange_rate', __('fx.rate_invalid'));
        }
    }
}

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
                'bail',
                'sometimes',
                'nullable',
                'string',
                'regex:/\A\d{1,12}(\.\d{1,6})?\z/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || preg_match('/\A\d{1,12}(\.\d{1,6})?\z/', $value) !== 1) {
                        return;
                    }

                    if (bccomp($value, '0', 6) <= 0) {
                        $fail(__('fx.rate_invalid'));
                    }
                },
            ],
        ];
    }

    /**
     * Kurs IDR wajib 1. Dipanggil dari withValidator() setelah rules dasar lulus.
     *
     * Pada PUT tanpa `currency`, mata uang tersimpan ($storedCurrency) dipakai agar kurs
     * 15000 tidak lolos untuk dokumen IDR.
     */
    protected function validateDocumentExchangeRate(
        Validator $validator,
        ?string $storedCurrency = null,
        bool $useInputCurrency = true,
    ): void {
        if ($validator->errors()->has('exchange_rate') || $validator->errors()->has('currency')) {
            return;
        }

        if (! $this->has('exchange_rate')) {
            return;
        }

        $rate = $this->input('exchange_rate');
        // Credit note tidak punya kolom currency: input `currency` tidak boleh mem-bypass aturan IDR (Blocker #4).
        $rawCurrency = $useInputCurrency ? $this->input('currency', $storedCurrency) : $storedCurrency;

        if ($rate === null || ! is_string($rate) || ! is_string($rawCurrency)) {
            return;
        }

        $currency = strtoupper(trim($rawCurrency));

        if ($currency !== Currency::BASE_IDR) {
            return;
        }

        if (bccomp($rate, '1', 6) !== 0) {
            $validator->errors()->add('exchange_rate', __('fx.rate_invalid'));
        }
    }
}

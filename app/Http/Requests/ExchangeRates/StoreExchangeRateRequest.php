<?php

namespace App\Http\Requests\ExchangeRates;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\ValidatesExchangeRatePayload;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

/**
 * Pembuatan kurs. Otorisasi cabang dijalankan di authorize(), SEBELUM validasi payload,
 * agar cabang lain tidak bisa dibedakan dari 422 (oracle).
 */
class StoreExchangeRateRequest extends AuthorizedFormRequest
{
    use ResolvesBranchScope;
    use ValidatesExchangeRatePayload;

    public function authorize(): bool
    {
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId === null) {
            return true;
        }

        $requested = $this->input('branch_id');

        // Kurs global (branch_id null) hanya boleh dibuat user tanpa pembatasan cabang.
        if ($requested === null || $requested === '') {
            throw ApiErrorException::translated(403, 'fx.global_rate_forbidden', 'fx.global_rate_forbidden');
        }

        // Cabang lain (atau tipe tak valid yang bukan integer) -> 404 seragam sebelum validasi.
        if (is_int($requested) || (is_string($requested) && ctype_digit($requested))) {
            if ((int) $requested !== $allowedBranchId) {
                abort(404);
            }
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->exchangeRatePayloadRules(isCreate: true),
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateExchangeRateRules($validator, [
                'from_currency' => $this->input('from_currency'),
                'to_currency' => $this->input('to_currency'),
                'rate_type' => $this->input('rate_type'),
                'effective_from' => $this->input('effective_from'),
                'effective_to' => $this->input('effective_to'),
                'branch_id' => $this->input('branch_id'),
            ], null);
        });
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->normalizeExchangeRateCurrencies($this->only(['from_currency', 'to_currency'])));

        if (! $this->has('to_currency') || $this->input('to_currency') === null) {
            $this->merge(['to_currency' => 'IDR']);
        }
    }
}

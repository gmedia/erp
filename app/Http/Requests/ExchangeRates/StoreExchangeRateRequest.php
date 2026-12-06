<?php

namespace App\Http\Requests\ExchangeRates;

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

        $this->authorizeRequestedBranchId($this->input('branch_id'), $allowedBranchId);

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->exchangeRatePayloadRules(isCreate: true),
            'branch_id' => $this->exchangeRateBranchIdRules(nullable: true),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $branchId = $this->parsePositiveBranchId($this->input('branch_id'));

            $this->validateExchangeRateRules($validator, [
                'from_currency' => $this->input('from_currency'),
                'to_currency' => $this->input('to_currency'),
                'rate_type' => $this->input('rate_type'),
                'effective_from' => $this->input('effective_from'),
                'effective_to' => $this->input('effective_to'),
                'branch_id' => $branchId,
                'company_id' => $this->resolveExchangeRateCompanyId($branchId),
            ], null);
        });
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->normalizeExchangeRateCurrencies($this->only(['from_currency', 'to_currency'])));

        // Hanya key yang tidak dikirim yang default ke IDR; `null` eksplisit ditolak 422.
        if (! $this->has('to_currency')) {
            $this->merge(['to_currency' => 'IDR']);
        }
    }
}

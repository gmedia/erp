<?php

namespace App\Http\Requests\ExchangeRates;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\ValidatesExchangeRatePayload;
use App\Models\ExchangeRate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

/**
 * Pembaruan kurs. Otorisasi cabang dijalankan di authorize(), SEBELUM validasi payload:
 * - kurs cabang lain -> 404 (termasuk payload `{}`, agar tidak ada oracle 422);
 * - kurs global oleh user ber-cabang -> 403;
 * - memindahkan kurs ke cabang lain -> 404; memindahkan ke `null` (global) -> 403.
 */
class UpdateExchangeRateRequest extends AuthorizedFormRequest
{
    use ResolvesBranchScope;
    use ValidatesExchangeRatePayload;

    public function authorize(): bool
    {
        /** @var ExchangeRate|null $rate */
        $rate = $this->route('exchange_rate');
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId === null || $rate === null) {
            return true;
        }

        if ($rate->branch_id === null) {
            throw ApiErrorException::translated(403, 'fx.global_rate_forbidden', 'fx.global_rate_forbidden');
        }

        if ($rate->branch_id !== $allowedBranchId) {
            abort(404);
        }

        // Memindahkan kurs ke cabang lain (atau menghapus cabang) ditolak sebelum validasi.
        if ($this->has('branch_id')) {
            $this->authorizeRequestedBranchId($this->input('branch_id'), $allowedBranchId);
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->exchangeRatePayloadRules(isCreate: false),
            'branch_id' => $this->exchangeRateBranchIdRules(nullable: true, sometimes: true),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var ExchangeRate $rate */
            $rate = $this->route('exchange_rate');

            $branchId = $this->has('branch_id')
                ? $this->parsePositiveBranchId($this->input('branch_id'))
                : $rate->branch_id;

            $this->validateExchangeRateRules($validator, [
                'from_currency' => $this->input('from_currency', $rate->from_currency),
                'to_currency' => $this->input('to_currency', $rate->to_currency),
                'rate_type' => $this->input('rate_type', $rate->rate_type),
                'effective_from' => $this->input('effective_from', $rate->effective_from->toDateString()),
                'effective_to' => $this->has('effective_to')
                    ? $this->input('effective_to')
                    : $rate->effective_to?->toDateString(),
                'branch_id' => $branchId,
                'company_id' => $this->has('branch_id')
                    ? $this->resolveExchangeRateCompanyId($branchId)
                    : $rate->company_id,
            ], $rate->id);
        });
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->normalizeExchangeRateCurrencies($this->only(['from_currency', 'to_currency'])));
    }
}

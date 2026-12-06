<?php

namespace App\Http\Requests\Currencies;

use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Currency;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

/**
 * Kode dan penanda basis mata uang tidak boleh diubah lewat API (Rule: prohibited).
 * Mata uang basis (IDR) tidak boleh dinonaktifkan.
 */
class UpdateCurrencyRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'code' => ['prohibited'],
            'is_base' => ['prohibited'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'symbol' => ['sometimes', 'required', 'string', 'max:16'],
            'decimal_places' => ['sometimes', 'required', 'integer', 'between:0,6'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->hasAny(['is_active', 'code', 'is_base'])) {
                return;
            }

            /** @var Currency|null $currency */
            $currency = $this->route('currency');

            if ($currency?->is_base === true && $this->has('is_active') && ! $this->boolean('is_active')) {
                throw ApiErrorException::translated(
                    422,
                    'fx.base_currency_cannot_deactivate',
                    'fx.base_currency_cannot_deactivate',
                );
            }
        });
    }
}

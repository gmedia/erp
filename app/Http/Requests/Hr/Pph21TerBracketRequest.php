<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Hr\Concerns\ValidatesEffectiveRange;
use App\Models\Pph21TerBracket;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi lapisan TER PPh 21 (T3A-PR4, #1037).
 *
 * Rentang batas bruto harus naik (`gross_to > gross_from`), dan lapisan dalam satu kategori
 * tidak boleh tumpang tindih pada rentang tanggal berlaku yang sama.
 */
class Pph21TerBracketRequest extends AuthorizedFormRequest
{
    use ValidatesEffectiveRange;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'category' => [$required, Rule::in(['A', 'B', 'C'])],
            'gross_from' => [$required, 'numeric', 'min:0', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'gross_to' => ['nullable', 'numeric', 'min:0', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'rate_percent' => [$required, 'numeric', 'min:0', 'max:100', 'regex:/^\d{1,2}(\.\d{1,4})?$/'],
            'effective_from' => [$required, 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        /** @var Pph21TerBracket|null $current */
        $current = $this->route('pph21TerBracket');
        $category = $this->input('category', $current?->category);

        return [
            function (Validator $validator): void {
                $from = $this->input('gross_from');
                $to = $this->input('gross_to');

                if (! is_numeric($from) || ! is_numeric($to)) {
                    return;
                }

                if (bccomp((string) $to, (string) $from, 2) !== 1) {
                    $validator->errors()->add('gross_to', __('payroll.gross_range_invalid'));
                }
            },
            $this->effectiveRangeRule(
                Pph21TerBracket::class,
                ['category' => $category],
                $current,
            ),
        ];
    }
}

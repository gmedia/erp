<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Hr\Concerns\ValidatesEffectiveRange;
use App\Models\Pph21ProgressiveBracket;
use Illuminate\Validation\Validator;

/**
 * Validasi lapisan progresif Pasal 17 (T3A-PR4, #1037).
 *
 * Lapisan progresif bersifat global (tanpa kunci kategori), sehingga rentang tanggal tidak boleh
 * tumpang tindih terhadap lapisan lain yang berlaku bersamaan.
 */
class Pph21ProgressiveBracketRequest extends AuthorizedFormRequest
{
    use ValidatesEffectiveRange;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'taxable_from' => [$required, 'numeric', 'min:0', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'taxable_to' => ['nullable', 'numeric', 'min:0', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'rate_percent' => [$required, 'numeric', 'min:0', 'max:99.9999', 'regex:/^\d{1,2}(\.\d{1,4})?$/'],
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
        /** @var Pph21ProgressiveBracket|null $current */
        $current = $this->route('pph21ProgressiveBracket');

        return [
            function (Validator $validator) use ($current): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $from = $this->amountValue('taxable_from', $current);
                $to = $this->amountValue('taxable_to', $current);

                if ($from === null || $to === null) {
                    return;
                }

                if (bccomp($to, $from, 2) !== 1) {
                    $validator->errors()->add('taxable_to', __('payroll.gross_range_invalid'));
                }
            },
            $this->effectiveRangeRule(
                Pph21ProgressiveBracket::class,
                [],
                $current,
                'taxable_from',
                'taxable_to',
            ),
        ];
    }
}

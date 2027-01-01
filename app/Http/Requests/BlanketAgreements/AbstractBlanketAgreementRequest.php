<?php

namespace App\Http\Requests\BlanketAgreements;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasCompanyUniqueRules;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Models\BlanketPurchaseAgreement;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Validator;

abstract class AbstractBlanketAgreementRequest extends AuthorizedFormRequest
{
    use HasCompanyUniqueRules;
    use HasSometimesArrayRules;
    use HasSupportedCurrencyRules;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $agreement = $this->route('blanketAgreement');
        $ignoreId = $agreement instanceof BlanketPurchaseAgreement ? $agreement->id : null;

        return [
            'branch_id' => $this->withSometimes(['bail', 'nullable', StrictPositiveInt::rule(), 'exists:branches,id']),
            'supplier_id' => $this->withSometimes(['bail', 'required', StrictPositiveInt::rule(), 'exists:suppliers,id']),
            'number' => $this->withSometimes([
                'nullable',
                'string',
                'max:60',
                $this->uniqueWithinCompany('blanket_purchase_agreements', 'number', $ignoreId),
            ]),
            'title' => $this->withSometimes(['bail', 'required', 'string', 'max:200']),
            'currency_code' => $this->withSometimes(['nullable', ...$this->supportedCurrencyRules()]),
            'start_date' => $this->withSometimes(['bail', 'required', 'date_format:Y-m-d']),
            'end_date' => $this->withSometimes(['bail', 'required', 'date_format:Y-m-d']),
            'max_amount' => $this->withSometimes(['bail', 'nullable', 'numeric', 'decimal:0,4', 'gte:0']),
            'terms' => $this->withSometimes(['nullable', 'string', 'max:5000']),
            'notes' => $this->withSometimes(['nullable', 'string', 'max:5000']),
            'items' => ['sometimes', 'array'],
            'items.*.product_id' => ['bail', 'required_with:items', StrictPositiveInt::rule(), 'exists:products,id'],
            'items.*.unit_id' => ['bail', 'required_with:items', StrictPositiveInt::rule(), 'exists:units,id'],
            'items.*.description' => ['bail', 'required_with:items', 'string', 'max:255'],
            'items.*.agreed_unit_price' => ['bail', 'required_with:items', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.contracted_qty' => ['bail', 'required_with:items', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $agreement = $this->route('blanketAgreement');
                $start = $this->input('start_date', $agreement instanceof BlanketPurchaseAgreement ? $agreement->start_date->toDateString() : null);
                $end = $this->input('end_date', $agreement instanceof BlanketPurchaseAgreement ? $agreement->end_date->toDateString() : null);

                if (! is_string($start) || ! is_string($end)) {
                    return;
                }

                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) !== 1) {
                    return;
                }

                if ($end < $start) {
                    $validator->errors()->add('end_date', __('blanket_agreement.invalid_period'));
                }
            },
        ];
    }
}

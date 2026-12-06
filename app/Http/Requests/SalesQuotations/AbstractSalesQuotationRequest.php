<?php

namespace App\Http\Requests\SalesQuotations;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationItem;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Aturan header & baris penawaran penjualan. Mata uang dikunci ke IDR (T1B-PR4).
 */
abstract class AbstractSalesQuotationRequest extends AuthorizedFormRequest
{
    use HasSupportedCurrencyRules;

    /**
     * Status yang boleh dikirim saat membuat/mengubah dokumen. Transisi lanjutan lewat endpoint transition.
     */
    public const CREATABLE_STATUSES = [
        SalesQuotation::STATUS_DRAFT,
    ];

    /** @var list<string> */
    public const ITEM_TYPES = [
        SalesQuotationItem::TYPE_STOCKABLE,
        SalesQuotationItem::TYPE_SERVICE,
        SalesQuotationItem::TYPE_NON_STOCK,
    ];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'quotation_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:64',
                Rule::unique('sales_quotations', 'quotation_number')
                    ->ignore($this->route('sales_quotation')),
            ],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'company_id' => ['sometimes', 'nullable', 'integer', 'exists:companies,id'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'quotation_date' => ['required', 'date'],
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'currency' => ['sometimes', ...$this->supportedCurrencyRules(), 'in:IDR'],
            'status' => ['sometimes', 'string', 'in:' . implode(',', self::CREATABLE_STATUSES)],
            'payment_terms' => ['sometimes', 'nullable', 'string', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.item_type' => ['required', 'string', 'in:' . implode(',', self::ITEM_TYPES)],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'items.*.description' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:500'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.discount_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_group_id' => ['sometimes', 'nullable', 'integer', 'exists:tax_groups,id'],
            'items.*.tax_rule_id' => ['sometimes', 'nullable', 'integer', 'exists:tax_rules,id'],
            'items.*.sort_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'items.*.price_source' => ['sometimes', 'nullable', 'string', 'in:price_list,catalog_default,manual_override'],
            'items.*.is_tax_inclusive' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * `valid_until` harus >= `quotation_date`. Pada PUT parsial, tanggal yang tidak dikirim
     * diambil dari dokumen tersimpan; `valid_until` eksplisit null tetap berarti "kosongkan".
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->hasAny(['quotation_date', 'valid_until'])) {
                return;
            }

            $quotationDate = $this->has('quotation_date')
                ? $this->input('quotation_date')
                : $this->storedQuotation()?->quotation_date?->toDateString();
            $validUntil = $this->has('valid_until')
                ? $this->input('valid_until')
                : $this->storedQuotation()?->valid_until?->toDateString();

            if ($validUntil === null || $quotationDate === null) {
                return;
            }

            if (strtotime((string) $validUntil) < strtotime((string) $quotationDate)) {
                $validator->errors()->add('valid_until', __('Valid until must be on or after the quotation date.'));
            }
        });
    }

    private function storedQuotation(): ?SalesQuotation
    {
        $route = $this->route('sales_quotation');

        return $route instanceof SalesQuotation ? $route : null;
    }
}

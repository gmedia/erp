<?php

namespace App\Http\Requests\Kontrabon;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Kontrabon;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi create/update Kontrabon (T7B1-PR3, #1582).
 *
 * Menerima `items: [{customer_invoice_id|supplier_bill_id}]` maupun bentuk ringkas
 * `customer_invoice_ids` / `supplier_bill_ids` (alias `invoice_ids` / `bill_ids`).
 */
class SaveKontrabonRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');
        $presence = $isUpdate ? ['sometimes', 'required'] : ['required'];

        return [
            'type' => [...$presence, 'string', Rule::in(Kontrabon::TYPES)],
            'branch_id' => ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:branches,id'],
            'customer_id' => ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:customers,id'],
            'supplier_id' => ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:suppliers,id'],
            'items' => $isUpdate ? ['sometimes', 'array', 'min:1'] : ['required', 'array', 'min:1'],
            'items.*' => ['array'],
            'items.*.customer_invoice_id' => ['nullable', 'bail', StrictPositiveInt::rule(), 'distinct', 'exists:customer_invoices,id'],
            'items.*.supplier_bill_id' => ['nullable', 'bail', StrictPositiveInt::rule(), 'distinct', 'exists:supplier_bills,id'],
            'agreed_due_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'status' => ['sometimes', 'string', Rule::in([Kontrabon::STATUS_DRAFT, Kontrabon::STATUS_SUBMITTED])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $route = $this->route('kontrabon');
            $existing = $route instanceof Kontrabon ? $route : null;
            $type = $this->input('type') ?? $existing?->type;

            if ($type === Kontrabon::TYPE_RECEIVABLE) {
                $customerId = $this->input('customer_id', $existing?->customer_id);

                if ($customerId === null || $customerId === '') {
                    $validator->errors()->add('customer_id', __('kontrabon.customer_required'));
                }

                if ($this->input('supplier_id') !== null) {
                    $validator->errors()->add('supplier_id', __('kontrabon.item_document_required'));
                }
            }

            if ($type === Kontrabon::TYPE_PAYABLE) {
                $supplierId = $this->input('supplier_id', $existing?->supplier_id);

                if ($supplierId === null || $supplierId === '') {
                    $validator->errors()->add('supplier_id', __('kontrabon.supplier_required'));
                }

                if ($this->input('customer_id') !== null) {
                    $validator->errors()->add('customer_id', __('kontrabon.item_document_required'));
                }
            }

            foreach ((array) $this->input('items', []) as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }

                $hasInvoice = ($item['customer_invoice_id'] ?? null) !== null;
                $hasBill = ($item['supplier_bill_id'] ?? null) !== null;

                if ($hasInvoice === $hasBill) {
                    $validator->errors()->add("items.{$index}", __('kontrabon.item_document_required'));

                    continue;
                }

                if ($type === Kontrabon::TYPE_RECEIVABLE && ! $hasInvoice) {
                    $validator->errors()->add("items.{$index}", __('kontrabon.item_document_required'));
                }

                if ($type === Kontrabon::TYPE_PAYABLE && ! $hasBill) {
                    $validator->errors()->add("items.{$index}", __('kontrabon.item_document_required'));
                }
            }
        });
    }

    protected function prepareForValidation(): void
    {
        $route = $this->route('kontrabon');
        $type = $this->input('type');

        if ((! is_string($type) || $type === '') && $route instanceof Kontrabon) {
            $type = $route->type;
        }

        if (is_array($this->input('items'))) {
            $this->merge([
                'items' => array_map(function (mixed $item) use ($type): mixed {
                    if (is_array($item)) {
                        return $item;
                    }

                    return $type === Kontrabon::TYPE_PAYABLE
                        ? ['supplier_bill_id' => $item]
                        : ['customer_invoice_id' => $item];
                }, $this->input('items')),
            ]);

            return;
        }

        $flat = null;

        if ($type === Kontrabon::TYPE_RECEIVABLE) {
            $flat = $this->input('customer_invoice_ids') ?? $this->input('invoice_ids');
        } elseif ($type === Kontrabon::TYPE_PAYABLE) {
            $flat = $this->input('supplier_bill_ids') ?? $this->input('bill_ids');
        }

        if (is_array($flat)) {
            $this->merge([
                'items' => array_map(
                    fn (mixed $id): array => $type === Kontrabon::TYPE_PAYABLE
                        ? ['supplier_bill_id' => $id]
                        : ['customer_invoice_id' => $id],
                    $flat,
                ),
            ]);
        }
    }
}

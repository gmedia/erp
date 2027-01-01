<?php

namespace App\Http\Requests\PurchaseRfqs;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\PurchaseRfq;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class UpdatePurchaseRfqRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);
        $purchaseRfq = $this->route('purchaseRfq');
        $ignoreId = $purchaseRfq instanceof PurchaseRfq ? $purchaseRfq->id : null;

        return [
            'number' => [
                'sometimes',
                'nullable',
                'string',
                'max:64',
                Rule::unique('purchase_rfqs', 'number')
                    ->where('company_id', $companyId)
                    ->ignore($ignoreId),
            ],
            'branch_id' => ['sometimes', 'bail', 'nullable', StrictPositiveInt::rule(), 'exists:branches,id'],
            'purchase_request_id' => ['sometimes', 'bail', 'nullable', StrictPositiveInt::rule(), 'exists:purchase_requests,id'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'currency_code' => ['sometimes', 'nullable', 'string', 'size:3'],
            'due_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'items' => ['sometimes', 'nullable', 'array'],
            'items.*.product_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:products,id'],
            'items.*.unit_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:units,id'],
            'items.*.description' => ['nullable', 'string', 'max:500'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.target_unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:2000'],
            'suppliers' => ['sometimes', 'nullable', 'array'],
            'suppliers.*.supplier_id' => ['bail', 'required', 'distinct', StrictPositiveInt::rule(), 'exists:suppliers,id'],
            'suppliers.*.notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('suppliers') && $this->has('supplier_ids') && is_array($this->input('supplier_ids'))) {
            $this->merge([
                'suppliers' => collect($this->input('supplier_ids'))
                    ->map(fn (mixed $id): array => ['supplier_id' => $id])
                    ->all(),
            ]);
        }

        if ($this->has('suppliers') && is_array($this->input('suppliers'))) {
            $this->merge([
                'suppliers' => collect($this->input('suppliers'))
                    ->map(fn (mixed $supplier): mixed => is_array($supplier) ? $supplier : ['supplier_id' => $supplier])
                    ->all(),
            ]);
        }
    }
}

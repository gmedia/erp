<?php

namespace App\Http\Requests\ArReceipts;

use App\Http\Requests\Concerns\LocksPostedDocumentValues;
use App\Http\Requests\Concerns\ValidatesStatusTransition;
use App\Models\CustomerInvoice;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class UpdateArReceiptRequest extends AbstractArReceiptRequest
{
    use LocksPostedDocumentValues;
    use ValidatesStatusTransition;

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function ($validator): void {
            $document = $this->route('ar_receipt');
            $this->validateResultStatusTransition($validator, $document?->status);
            $this->validatePostedDocumentLock($validator, $document);
            $this->validateStoredAllocationCurrency(
                $validator,
                $document,
                CustomerInvoice::class,
                $document?->allocations()->pluck('customer_invoice_id') ?? [],
            );
        });
    }

    protected function resultStatusSources(): array
    {
        return [
            'reconciled' => ['confirmed', 'reconciled'],
            'cancelled' => ['draft', 'confirmed'],
            'void' => ['draft', 'confirmed'],
        ];
    }

    protected function receiptNumberUniqueRule(): string|object
    {
        return Rule::unique('ar_receipts', 'receipt_number')->ignore($this->route('ar_receipt'));
    }

    protected function usesSometimes(): bool
    {
        return true;
    }
}

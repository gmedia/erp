<?php

namespace App\Http\Requests\SupplierBills;

use App\Http\Requests\Concerns\LocksPostedDocumentValues;
use App\Http\Requests\Concerns\ValidatesStatusTransition;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class UpdateSupplierBillRequest extends AbstractSupplierBillRequest
{
    use LocksPostedDocumentValues {
        lockedValueFields as protected baseLockedValueFields;
    }
    use ValidatesStatusTransition;

    /** Stored statuses from which a PUT may set overdue. Drafts must be confirmed first. */
    private const OVERDUE_FROM = ['confirmed', 'partially_paid', 'overdue'];

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            $document = $this->route('supplierBill');
            $this->validateResultStatusTransition($validator, $document?->status);
            $this->validatePostedDocumentLock($validator, $document);
            // B5: PUT tanpa currency memakai mata uang tersimpan (IDR tidak boleh kurs selain 1).
            $this->validateDocumentExchangeRate($validator, $document?->currency);
            // Tautan baris PO tidak boleh lintas dokumen (anti tagih ganda, #1295).
            $this->validatePurchaseOrderItemOwnership($validator);
        });
    }

    /**
     * partially_paid dan paid hanya dikirim ulang bila sudah tersimpan (sumber kosong).
     * overdue mengikuti aturan lama: draft harus dikonfirmasi dulu.
     */
    protected function resultStatusSources(): array
    {
        return [
            'partially_paid' => [],
            'paid' => [],
            'overdue' => self::OVERDUE_FROM,
            // Issue #375 (review #426 butir 6): bill overdue tanpa pembayaran bisa dibatalkan.
            'cancelled' => ['draft', 'confirmed', 'overdue'],
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function lockedValueFields(): array
    {
        return [...$this->baseLockedValueFields(), 'tax_amount', 'discount_amount'];
    }

    protected function billNumberUniqueRule(): object
    {
        return Rule::unique('supplier_bills', 'bill_number')->ignore($this->route('supplierBill')?->id);
    }

    protected function usesSometimes(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected function totalAmountRules(): array
    {
        return $this->transactionAmountRules(['amount_paid', 'amount_due']);
    }
}

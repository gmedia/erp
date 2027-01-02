<?php

namespace App\Http\Requests\CustomerInvoices;

use App\Http\Requests\Concerns\LocksPostedDocumentValues;
use App\Http\Requests\Concerns\ValidatesStatusTransition;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class UpdateCustomerInvoiceRequest extends AbstractCustomerInvoiceRequest
{
    use LocksPostedDocumentValues;
    use ValidatesStatusTransition;

    /** Stored statuses from which a PUT may set overdue. Drafts must be sent first. */
    private const OVERDUE_FROM = ['sent', 'partially_paid', 'overdue'];

    public function rules(): array
    {
        return [
            ...parent::rules(),
            // Hanya untuk mempertahankan tautan pesanan/surat jalan (#2006). SyncCustomerInvoiceItemsAction memastikan
            // nilainya memang tersimpan di faktur ini.
            'items.*.id' => ['nullable', StrictPositiveInt::rule()],
            'items.*.sales_order_item_id' => ['nullable', StrictPositiveInt::rule()],
            'items.*.delivery_order_item_id' => ['nullable', StrictPositiveInt::rule()],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            $document = $this->route('customer_invoice');
            $this->validateResultStatusTransition($validator, $document?->status);
            $this->validatePostedDocumentLock($validator, $document);
            // B5: PUT tanpa currency memakai mata uang tersimpan (IDR tidak boleh kurs selain 1).
            $this->validateDocumentExchangeRate($validator, $document?->currency);
            $this->validateItemTaxRules($validator);
        });
    }

    /**
     * partially_paid dan paid hanya dikirim ulang bila sudah tersimpan (sumber kosong).
     * overdue mengikuti aturan lama: draft harus dikirim dulu.
     */
    protected function resultStatusSources(): array
    {
        return [
            'sent' => ['draft'],
            'partially_paid' => [],
            'paid' => [],
            'overdue' => self::OVERDUE_FROM,
            // Issue #375 (review #426 butir 6): invoice overdue tanpa pembayaran bisa dibatalkan.
            'cancelled' => ['draft', 'sent', 'overdue'],
            'void' => ['draft', 'sent', 'overdue'],
        ];
    }

    protected function invoiceNumberUniqueRule(): string|object
    {
        return Rule::unique('customer_invoices', 'invoice_number')->ignore($this->route('customer_invoice'));
    }

    protected function usesSometimes(): bool
    {
        return true;
    }
}

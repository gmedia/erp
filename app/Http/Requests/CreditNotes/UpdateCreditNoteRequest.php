<?php

namespace App\Http\Requests\CreditNotes;

use App\Http\Requests\Concerns\LocksPostedDocumentValues;
use App\Http\Requests\Concerns\ValidatesStatusTransition;
use App\Models\CreditNote;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class UpdateCreditNoteRequest extends AbstractCreditNoteRequest
{
    use LocksPostedDocumentValues;
    use ValidatesStatusTransition;

    private const RETURN_LOCKED_HEADER_FIELDS = [
        'credit_note_number', 'customer_id', 'customer_invoice_id', 'branch_id', 'department_id', 'fiscal_year_id',
        'credit_note_date', 'reason', 'exchange_rate',
    ];

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            $document = $this->route('creditNote');
            $this->validateResultStatusTransition($validator, $document?->status);
            $this->validatePostedDocumentLock($validator, $document);
            // Blocker #4: mata uang CN diturunkan dari invoice (input/tersimpan), bukan dari input `currency`.
            $this->validateDocumentExchangeRate($validator, $this->resolvedCreditNoteCurrency(), useInputCurrency: false);
        });
    }

    /**
     * Nota kredit dari retur penjualan mengikuti returnya: hanya catatan, teks baris, dan status yang boleh berubah
     * (#2005). Form edit selalu mengirim seluruh isi dokumen, jadi nilai yang sama dengan yang tersimpan tetap diterima.
     */
    public function changesSalesReturnValues(CreditNote $creditNote): bool
    {
        if ($creditNote->sales_return_id === null) {
            return false;
        }

        $headerFields = self::RETURN_LOCKED_HEADER_FIELDS;

        // Retur dari surat jalan yang belum difakturkan: fakturnya ditautkan belakangan, dan wajib ada untuk menerapkan.
        if ($creditNote->customer_invoice_id === null) {
            $headerFields = array_diff($headerFields, ['customer_invoice_id']);
        }

        return $this->changedLockedFields($creditNote, ['subtotal', 'tax_amount', 'grand_total'], $headerFields) !== [];
    }

    /** Draft boleh langsung applied dari form: controller mengonfirmasi lalu menerapkannya. */
    protected function resultStatusSources(): array
    {
        return [
            'confirmed' => ['draft'],
            'applied' => ['draft', 'confirmed'],
            // applied sudah posting (jurnal + sisa invoice); batal lewat jurnal pembalik (#375).
            'cancelled' => ['draft', 'confirmed', 'applied'],
            'void' => ['draft', 'confirmed', 'applied'],
        ];
    }

    protected function creditNoteNumberUniqueRule(): string|object
    {
        $creditNote = $this->route('creditNote');

        return Rule::unique('credit_notes', 'credit_note_number')
            ->ignore($creditNote instanceof CreditNote ? $creditNote->getKey() : $creditNote);
    }

    protected function usesSometimes(): bool
    {
        return true;
    }
}

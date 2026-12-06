<?php

namespace App\Http\Requests\CreditNotes;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\ValidatesAllocationCurrencyMatch;
use App\Http\Requests\Concerns\ValidatesDocumentExchangeRate;
use App\Models\CreditNote;
use App\Models\Currency;
use App\Models\CustomerInvoice;
use Illuminate\Contracts\Validation\Validator;

abstract class AbstractCreditNoteRequest extends AuthorizedFormRequest
{
    use HasSometimesArrayRules;
    use ValidatesAllocationCurrencyMatch;
    use ValidatesDocumentExchangeRate;

    public function rules(): array
    {
        return [
            ...$this->documentExchangeRateRules(),
            'credit_note_number' => $this->withSometimes([
                'nullable',
                'string',
                'max:255',
                $this->creditNoteNumberUniqueRule(),
            ]),
            'customer_id' => $this->withSometimes(['required', 'integer', 'exists:customers,id']),
            'customer_invoice_id' => $this->withSometimes(['nullable', 'integer', 'exists:customer_invoices,id']),
            'branch_id' => $this->withSometimes(['required', 'integer', 'exists:branches,id']),
            'department_id' => $this->withSometimes(['nullable', 'integer', 'exists:departments,id']),
            'fiscal_year_id' => $this->withSometimes(['required', 'integer', 'exists:fiscal_years,id']),
            'credit_note_date' => $this->withSometimes(['required', 'date']),
            'reason' => $this->withSometimes([
                'required',
                'string',
                'in:return,discount,correction,bad_debt,other',
            ]),
            'status' => $this->withSometimes([
                'required',
                'string',
                'in:draft,confirmed,applied,cancelled,void',
            ]),
            'notes' => $this->withSometimes(['nullable', 'string']),
            ...$this->totalAmountRules(),

            'items' => $this->itemsRules(),
            'items.*.product_id' => $this->nullableIntegerItemRule('exists:products,id'),
            'items.*.account_id' => [
                $this->itemRequiredRule(),
                'integer',
                $this->postableAccountRule(),
            ],
            'items.*.description' => [$this->itemRequiredRule(), 'string', 'max:255'],
            'items.*.quantity' => $this->requiredNumericItemRule('gt:0'),
            'items.*.unit_price' => $this->requiredNumericItemRule('min:0'),
            'items.*.tax_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.notes' => $this->nullableStringItemRule(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            // Blocker #4: `currency` dari input diabaikan (CN tidak punya kolom currency).
            $this->validateDocumentExchangeRate($validator, $this->resolvedCreditNoteCurrency(), useInputCurrency: false);
        });
    }

    /**
     * Mata uang credit note = mata uang invoice asal (credit_notes tidak punya kolom currency).
     *
     * - customer_invoice_id dikirim -> mata uang invoice tsb; null bila di luar cabang/tidak ada
     *   (zero cross-branch oracle, tanpa membocorkan keberadaan invoice).
     * - tidak dikirim, tapi tersimpan invoice -> mata uang invoice tersimpan.
     * - credit note standalone -> IDR.
     */
    protected function resolvedCreditNoteCurrency(): ?string
    {
        if ($this->has('customer_invoice_id') && $this->input('customer_invoice_id') !== null) {
            return $this->invoiceCurrency();
        }

        $stored = $this->route('creditNote');

        if ($stored instanceof CreditNote && $stored->customer_invoice_id !== null) {
            return $this->storedInvoiceCurrency($stored);
        }

        return Currency::BASE_IDR;
    }

    /**
     * Mata uang invoice asal. Invoice di luar cabang user dianggap tidak ada (null).
     */
    protected function invoiceCurrency(): ?string
    {
        $invoiceId = $this->input('customer_invoice_id');

        if ($invoiceId === null || ! is_numeric($invoiceId)) {
            return null;
        }

        $currency = $this->scopedDocumentQuery(CustomerInvoice::class, (int) $invoiceId)->value('currency');

        return is_string($currency) ? $currency : null;
    }

    /**
     * Mata uang invoice tersimpan pada credit note.
     */
    protected function storedInvoiceCurrency(?CreditNote $document): ?string
    {
        if ($document === null || $document->customer_invoice_id === null) {
            return null;
        }

        return $document->customerInvoice()->value('currency');
    }

    abstract protected function creditNoteNumberUniqueRule(): string|object;

    abstract protected function usesSometimes(): bool;

    protected function totalAmountRules(): array
    {
        return [];
    }
}

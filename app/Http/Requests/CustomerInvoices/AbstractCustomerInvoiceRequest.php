<?php

namespace App\Http\Requests\CustomerInvoices;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasInvoiceLikeRules;
use App\Http\Requests\Concerns\ValidatesDocumentExchangeRate;
use App\Models\CustomerInvoice;
use App\Models\TaxRule;
use App\Services\Tax\LineTaxSnapshotCalculator;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Contracts\Validation\Validator;

abstract class AbstractCustomerInvoiceRequest extends AuthorizedFormRequest
{
    use HasInvoiceLikeRules;
    use ValidatesDocumentExchangeRate;

    public function rules(): array
    {
        return [
            ...$this->documentExchangeRateRules(),
            'invoice_number' => $this->withSometimes([
                'nullable',
                'string',
                'max:255',
                $this->invoiceNumberUniqueRule(),
            ]),
            'customer_id' => $this->withSometimes(['required', 'integer', 'exists:customers,id']),
            'invoice_date' => $this->withSometimes(['required', 'date']),
            'due_date' => $this->withSometimes(['required', 'date']),
            ...$this->invoiceLikeHeaderRules(),
            'status' => $this->withSometimes([
                'required',
                'string',
                // POST tidak boleh membuat invoice langsung berstatus hasil pembayaran.
                // PUT boleh mengirim ulang status tersimpan atau mentransisikan sent -> overdue.
                $this->usesSometimes()
                    ? 'in:draft,sent,overdue,partially_paid,paid,cancelled,void'
                    : 'in:draft,sent,cancelled,void',
            ]),
            ...$this->totalAmountRules(),

            ...$this->invoiceLikeItemRules(),
            'items.*.tax_rule_id' => ['nullable', StrictPositiveInt::rule(), 'exists:tax_rules,id'],
            'items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            $this->validateDocumentExchangeRate($validator);
            $this->validateItemTaxRules($validator);
        });
    }

    /**
     * Aturan per baris wajib milik perusahaan aktif (kecuali id yang sudah tersimpan di faktur route),
     * arah penjualan (`ppn_output`, bukan withholding), dan sudah lolos gerbang U6.
     */
    protected function validateItemTaxRules(Validator $validator): void
    {
        $items = $this->input('items');

        if (! is_array($items)) {
            return;
        }

        $ids = [];

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $attribute = "items.{$index}.tax_rule_id";
            $raw = $item['tax_rule_id'] ?? null;

            if ($raw === null || $raw === '' || $validator->errors()->has($attribute)) {
                continue;
            }

            $id = StrictPositiveInt::coerce($raw);

            if ($id !== null) {
                $ids[$index] = $id;
            }
        }

        if ($ids === []) {
            return;
        }

        $rules = TaxRule::query()->whereKey(array_values(array_unique($ids)))->get()->keyBy('id');
        $resolver = app(CompanyScopeResolver::class);
        $companyId = $resolver->resolve($this);
        $storedRuleIds = $this->storedInvoiceTaxRuleIds();
        $lineTax = app(LineTaxSnapshotCalculator::class);

        foreach ($ids as $index => $id) {
            $attribute = "items.{$index}.tax_rule_id";
            $rule = $rules->get($id);

            if (! $rule instanceof TaxRule) {
                continue;
            }

            $ruleCompanyId = $resolver->normalizeCompanyId($rule->company_id !== null ? (int) $rule->company_id : null);

            if ($companyId !== null && $ruleCompanyId !== $companyId && ! in_array($id, $storedRuleIds, true)) {
                $validator->errors()->add($attribute, __('customer_invoices.tax_rule_company_invalid'));

                continue;
            }

            if (! $lineTax->supportsDirection($rule, LineTaxSnapshotCalculator::OUTPUT_VAT_TYPE)) {
                $validator->errors()->add($attribute, __('customer_invoices.tax_rule_direction_invalid'));

                continue;
            }

            if (! $rule->isConsultantApproved()) {
                $validator->errors()->add($attribute, __('customer_invoices.tax_rule_u6_required'));
            }
        }
    }

    abstract protected function invoiceNumberUniqueRule(): string|object;

    abstract protected function usesSometimes(): bool;

    protected function totalAmountRules(): array
    {
        return [];
    }

    /**
     * @return list<int>
     */
    private function storedInvoiceTaxRuleIds(): array
    {
        $invoice = $this->route('customer_invoice');

        if (! $invoice instanceof CustomerInvoice) {
            return [];
        }

        return $invoice->items()
            ->whereNotNull('tax_rule_id')
            ->pluck('tax_rule_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }
}

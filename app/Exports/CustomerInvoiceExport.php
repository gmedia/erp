<?php

namespace App\Exports;

use App\Exports\Concerns\AppliesNumericRangeFilters;
use App\Exports\Concerns\BaseExport;
use App\Exports\Concerns\ExportsNumberFormats;
use App\Models\CustomerInvoice;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;

class CustomerInvoiceExport extends BaseExport implements WithColumnFormatting
{
    use AppliesNumericRangeFilters;
    use ExportsNumberFormats;

    protected array $defaultSortColumns = ['invoice_date', 'invoice_number'];

    public function query(): Builder
    {
        $query = CustomerInvoice::query()->with(['customer', 'branch', 'department', 'fiscalYear']);

        $this->applyConfiguredFilters($query, $this->filters, ['invoice_number', 'payment_terms', 'notes'], [
            'customer_id' => 'customer_id',
            'branch_id' => 'branch_id',
            'fiscal_year_id' => 'fiscal_year_id',
            'status' => 'status',
            'currency' => 'currency',
        ], [
            'invoice_date' => ['from' => 'invoice_date_from', 'to' => 'invoice_date_to'],
            'due_date' => ['from' => 'due_date_from', 'to' => 'due_date_to'],
        ], [
            'invoice_number',
            'invoice_date',
            'due_date',
            'currency',
            'status',
            'grand_total',
            'amount_due',
            'created_at',
        ]);
        $this->applyNumericRangeFilters($query, $this->filters, [
            'grand_total' => ['min' => 'grand_total_min', 'max' => 'grand_total_max'],
            'amount_due' => ['min' => 'amount_due_min', 'max' => 'amount_due_max'],
        ]);

        return $query;
    }

    /**
     * @return array<string, callable(mixed): mixed>
     */
    protected function columns(): array
    {
        return [
            'ID' => fn (CustomerInvoice $invoice): mixed => $invoice->id,
            'Invoice Number' => fn (CustomerInvoice $invoice): mixed => $invoice->invoice_number,
            'Customer' => fn (CustomerInvoice $invoice): mixed => $this->relatedAttribute($invoice, 'customer', 'name'),
            'Branch' => fn (CustomerInvoice $invoice): mixed => $this->relatedAttribute($invoice, 'branch', 'name'),
            'Department' => fn (CustomerInvoice $invoice): mixed => $this->relatedAttribute(
                $invoice,
                'department',
                'name'
            ),
            'Fiscal Year' => fn (CustomerInvoice $invoice): mixed => $this->relatedAttribute(
                $invoice,
                'fiscalYear',
                'name'
            ),
            'Invoice Date' => fn (CustomerInvoice $invoice): mixed => $this->formatDateValue(
                $invoice->invoice_date,
                'Y-m-d'
            ),
            'Due Date' => fn (CustomerInvoice $invoice): mixed => $this->formatDateValue(
                $invoice->due_date,
                'Y-m-d'
            ),
            'Payment Terms' => fn (CustomerInvoice $invoice): mixed => $invoice->payment_terms,
            'Currency' => fn (CustomerInvoice $invoice): mixed => $invoice->currency,
            'Status' => fn (CustomerInvoice $invoice): mixed => $invoice->status,
            'Subtotal' => fn (CustomerInvoice $invoice): mixed => $this->numericValue($invoice->subtotal),
            'Tax Amount' => fn (CustomerInvoice $invoice): mixed => $this->numericValue($invoice->tax_amount),
            'Discount Amount' => fn (CustomerInvoice $invoice): mixed => $this->numericValue($invoice->discount_amount),
            'Grand Total' => fn (CustomerInvoice $invoice): mixed => $this->numericValue($invoice->grand_total),
            'Amount Received' => fn (CustomerInvoice $invoice): mixed => $this->numericValue($invoice->amount_received),
            'Credit Note Amount' => fn (CustomerInvoice $invoice): mixed => $this->numericValue(
                $invoice->credit_note_amount
            ),
            'Amount Due' => fn (CustomerInvoice $invoice): mixed => $this->numericValue($invoice->amount_due),
            'Notes' => fn (CustomerInvoice $invoice): mixed => $invoice->notes,
            'Created At' => fn (CustomerInvoice $invoice): mixed => $this->formatIso8601($invoice->created_at),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function currencyColumnHeadings(): array
    {
        return [
            'Subtotal',
            'Tax Amount',
            'Discount Amount',
            'Grand Total',
            'Amount Received',
            'Credit Note Amount',
            'Amount Due',
        ];
    }
}

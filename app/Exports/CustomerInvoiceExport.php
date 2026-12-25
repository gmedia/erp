<?php

namespace App\Exports;

use App\Domain\CustomerInvoices\CustomerInvoiceFilterService;
use App\Exports\Concerns\BaseExport;
use App\Exports\Concerns\ExportsNumberFormats;
use App\Models\CustomerInvoice;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;

class CustomerInvoiceExport extends BaseExport implements WithColumnFormatting
{
    use ExportsNumberFormats;

    protected array $defaultSortColumns = ['invoice_date', 'invoice_number'];

    public function query(): Builder
    {
        $query = CustomerInvoice::query()->with(['customer', 'branch', 'department', 'fiscalYear']);

        $this->applyTransactionListFilters($query, $this->filters, app(CustomerInvoiceFilterService::class), 'customer_invoices');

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
            'Down Payment Applied' => fn (CustomerInvoice $invoice): mixed => $this->numericValue(
                $invoice->down_payment_applied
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
            'Down Payment Applied',
            'Amount Due',
        ];
    }
}

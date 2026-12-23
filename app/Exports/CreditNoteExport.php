<?php

namespace App\Exports;

use App\Exports\Concerns\AppliesNumericRangeFilters;
use App\Exports\Concerns\BaseExport;
use App\Exports\Concerns\ExportsNumberFormats;
use App\Models\CreditNote;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;

class CreditNoteExport extends BaseExport implements WithColumnFormatting
{
    use AppliesNumericRangeFilters;
    use ExportsNumberFormats;

    protected array $defaultSortColumns = ['credit_note_date', 'credit_note_number'];

    public function query(): Builder
    {
        $query = CreditNote::query()->with(['customer', 'customerInvoice', 'branch', 'department', 'fiscalYear']);

        $this->applyConfiguredFilters($query, $this->filters, ['credit_note_number', 'notes'], [
            'customer_id' => 'customer_id',
            'customer_invoice_id' => 'customer_invoice_id',
            'branch_id' => 'branch_id',
            'fiscal_year_id' => 'fiscal_year_id',
            'reason' => 'reason',
            'status' => 'status',
        ], [
            'credit_note_date' => ['from' => 'credit_note_date_from', 'to' => 'credit_note_date_to'],
        ], [
            'credit_note_number',
            'credit_note_date',
            'reason',
            'status',
            'grand_total',
            'created_at',
        ]);
        $this->applyNumericRangeFilters($query, $this->filters, [
            'grand_total' => ['min' => 'grand_total_min', 'max' => 'grand_total_max'],
        ]);

        return $query;
    }

    /**
     * @return array<string, callable(mixed): mixed>
     */
    protected function columns(): array
    {
        return [
            'ID' => fn (CreditNote $cn): mixed => $cn->id,
            'Credit Note Number' => fn (CreditNote $cn): mixed => $cn->credit_note_number,
            'Customer' => fn (CreditNote $cn): mixed => $this->relatedAttribute($cn, 'customer', 'name'),
            'Invoice Number' => fn (CreditNote $cn): mixed => $this->relatedAttribute(
                $cn,
                'customerInvoice',
                'invoice_number'
            ),
            'Branch' => fn (CreditNote $cn): mixed => $this->relatedAttribute($cn, 'branch', 'name'),
            'Department' => fn (CreditNote $cn): mixed => $this->relatedAttribute($cn, 'department', 'name'),
            'Fiscal Year' => fn (CreditNote $cn): mixed => $this->relatedAttribute($cn, 'fiscalYear', 'name'),
            'Credit Note Date' => fn (CreditNote $cn): mixed => $this->formatDateValue($cn->credit_note_date, 'Y-m-d'),
            'Reason' => fn (CreditNote $cn): mixed => $cn->reason,
            'Status' => fn (CreditNote $cn): mixed => $cn->status,
            'Subtotal' => fn (CreditNote $cn): mixed => $this->numericValue($cn->subtotal),
            'Tax Amount' => fn (CreditNote $cn): mixed => $this->numericValue($cn->tax_amount),
            'Grand Total' => fn (CreditNote $cn): mixed => $this->numericValue($cn->grand_total),
            'Notes' => fn (CreditNote $cn): mixed => $cn->notes,
            'Created At' => fn (CreditNote $cn): mixed => $this->formatIso8601($cn->created_at),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function currencyColumnHeadings(): array
    {
        return ['Subtotal', 'Tax Amount', 'Grand Total'];
    }
}

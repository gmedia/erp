<?php

namespace App\Exports;

use App\Domain\CreditNotes\CreditNoteFilterService;
use App\Exports\Concerns\BaseExport;
use App\Exports\Concerns\ExportsNumberFormats;
use App\Models\CreditNote;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;

class CreditNoteExport extends BaseExport implements WithColumnFormatting
{
    use ExportsNumberFormats;

    protected array $defaultSortColumns = ['credit_note_date', 'credit_note_number'];

    public function query(): Builder
    {
        $query = CreditNote::query()->with(['customer', 'customerInvoice', 'branch', 'department', 'fiscalYear']);

        $this->applyTransactionListFilters($query, $this->filters, app(CreditNoteFilterService::class), 'credit_notes');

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

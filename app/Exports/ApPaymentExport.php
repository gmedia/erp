<?php

namespace App\Exports;

use App\Exports\Concerns\AppliesNumericRangeFilters;
use App\Exports\Concerns\BaseExport;
use App\Exports\Concerns\ExportsNumberFormats;
use App\Models\ApPayment;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;

class ApPaymentExport extends BaseExport implements WithColumnFormatting
{
    use AppliesNumericRangeFilters;
    use ExportsNumberFormats;

    protected array $defaultSortColumns = ['payment_date', 'payment_number'];

    public function query(): Builder
    {
        $query = ApPayment::query()->with(['supplier', 'branch', 'bankAccount']);

        $this->applyConfiguredFilters($query, $this->filters, ['payment_number', 'reference', 'notes'], [
            'supplier_id' => 'supplier_id',
            'branch_id' => 'branch_id',
            'fiscal_year_id' => 'fiscal_year_id',
            'bank_account_id' => 'bank_account_id',
            'status' => 'status',
            'payment_method' => 'payment_method',
            'currency' => 'currency',
        ], [
            'payment_date' => ['from' => 'payment_date_from', 'to' => 'payment_date_to'],
        ], [
            'payment_number',
            'payment_date',
            'payment_method',
            'currency',
            'status',
            'total_amount',
            'total_allocated',
            'created_at',
        ]);
        $this->applyNumericRangeFilters($query, $this->filters, [
            'total_amount' => ['min' => 'total_amount_min', 'max' => 'total_amount_max'],
        ]);

        return $query;
    }

    /**
     * @return array<string, callable(mixed): mixed>
     */
    protected function columns(): array
    {
        return [
            'ID' => fn (ApPayment $payment): mixed => $payment->id,
            'Payment Number' => fn (ApPayment $payment): mixed => $payment->payment_number,
            'Supplier' => fn (ApPayment $payment): mixed => $this->relatedAttribute($payment, 'supplier', 'name'),
            'Branch' => fn (ApPayment $payment): mixed => $this->relatedAttribute($payment, 'branch', 'name'),
            'Bank Account' => fn (ApPayment $payment): mixed => $this->relatedAttribute(
                $payment,
                'bankAccount',
                'name',
            ),
            'Payment Date' => fn (ApPayment $payment): mixed => $this->formatDateValue($payment->payment_date, 'Y-m-d'),
            'Payment Method' => fn (ApPayment $payment): mixed => $payment->payment_method,
            'Currency' => fn (ApPayment $payment): mixed => $payment->currency,
            'Status' => fn (ApPayment $payment): mixed => $payment->status,
            'Total Amount' => fn (ApPayment $payment): mixed => $this->numericValue($payment->total_amount),
            'Total Allocated' => fn (ApPayment $payment): mixed => $this->numericValue($payment->total_allocated),
            'Total Unallocated' => fn (ApPayment $payment): mixed => $this->numericValue($payment->total_unallocated),
            'Reference' => fn (ApPayment $payment): mixed => $payment->reference,
            'Notes' => fn (ApPayment $payment): mixed => $payment->notes,
            'Created At' => fn (ApPayment $payment): mixed => $this->formatIso8601($payment->created_at),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function currencyColumnHeadings(): array
    {
        return ['Total Amount', 'Total Allocated', 'Total Unallocated'];
    }
}

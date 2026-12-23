<?php

namespace App\Exports;

use App\Exports\Concerns\AppliesNumericRangeFilters;
use App\Exports\Concerns\BaseExport;
use App\Exports\Concerns\ExportsNumberFormats;
use App\Models\PurchaseRequest;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;

class PurchaseRequestExport extends BaseExport implements WithColumnFormatting
{
    use AppliesNumericRangeFilters;
    use ExportsNumberFormats;

    protected array $defaultSortColumns = ['request_date', 'pr_number'];

    public function query(): Builder
    {
        $query = PurchaseRequest::query()->with(['branch', 'department', 'requester']);

        $this->applyConfiguredFilters(
            $query,
            $this->filters,
            ['pr_number', 'notes', 'rejection_reason'],
            [
                'branch_id' => 'branch_id',
                'department_id' => 'department_id',
                'requested_by' => 'requested_by',
                'priority' => 'priority',
                'status' => 'status',
            ],
            [
                'request_date' => ['from' => 'request_date_from', 'to' => 'request_date_to'],
                'required_date' => ['from' => 'required_date_from', 'to' => 'required_date_to'],
            ],
            ['pr_number', 'request_date', 'required_date', 'priority', 'status', 'estimated_amount', 'created_at'],
        );
        $this->applyNumericRangeFilters($query, $this->filters, [
            'estimated_amount' => ['min' => 'estimated_amount_min', 'max' => 'estimated_amount_max'],
        ]);

        return $query;
    }

    /**
     * @return array<string, callable(mixed): mixed>
     */
    protected function columns(): array
    {
        return [
            'ID' => fn (PurchaseRequest $pr): mixed => $pr->id,
            'PR Number' => fn (PurchaseRequest $pr): mixed => $pr->pr_number,
            'Branch' => fn (PurchaseRequest $pr): mixed => $this->relatedAttribute($pr, 'branch', 'name'),
            'Department' => fn (PurchaseRequest $pr): mixed => $this->relatedAttribute($pr, 'department', 'name'),
            'Requested By' => fn (PurchaseRequest $pr): mixed => $this->relatedAttribute($pr, 'requester', 'name'),
            'Request Date' => fn (PurchaseRequest $pr): mixed => $this->formatDateValue($pr->request_date, 'Y-m-d'),
            'Required Date' => fn (PurchaseRequest $pr): mixed => $this->formatDateValue($pr->required_date, 'Y-m-d'),
            'Priority' => fn (PurchaseRequest $pr): mixed => $pr->priority,
            'Status' => fn (PurchaseRequest $pr): mixed => $pr->status,
            'Estimated Amount' => fn (PurchaseRequest $pr): mixed => $this->numericValue($pr->estimated_amount),
            'Notes' => fn (PurchaseRequest $pr): mixed => $pr->notes,
            'Created At' => fn (PurchaseRequest $pr): mixed => $this->formatIso8601($pr->created_at),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function currencyColumnHeadings(): array
    {
        return ['Estimated Amount'];
    }
}

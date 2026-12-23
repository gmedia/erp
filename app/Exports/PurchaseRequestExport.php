<?php

namespace App\Exports;

use App\Domain\PurchaseRequests\PurchaseRequestFilterService;
use App\Exports\Concerns\BaseExport;
use App\Exports\Concerns\ExportsNumberFormats;
use App\Models\PurchaseRequest;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;

class PurchaseRequestExport extends BaseExport implements WithColumnFormatting
{
    use ExportsNumberFormats;

    protected array $defaultSortColumns = ['request_date', 'pr_number'];

    public function query(): Builder
    {
        $query = PurchaseRequest::query()->with(['branch', 'department', 'requester']);

        $this->applyTransactionListFilters($query, $this->filters, app(PurchaseRequestFilterService::class), 'purchase_requests');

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

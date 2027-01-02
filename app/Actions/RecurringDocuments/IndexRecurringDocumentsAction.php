<?php

namespace App\Actions\RecurringDocuments;

use App\Http\Requests\RecurringDocuments\IndexRecurringDocumentRequest;
use App\Models\RecurringDocument;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class IndexRecurringDocumentsAction
{
    public function execute(IndexRecurringDocumentRequest $request, ?int $companyId, ?int $branchId): LengthAwarePaginator
    {
        $query = RecurringDocument::query()
            ->with([
                'customer:id,ulid,name',
                'supplier:id,ulid,name',
                'branch:id,name',
                'creator:id,name',
                'updater:id,name',
                'lines.product:id,ulid,code,name',
                'lines.account:id,code,name',
                'lines.unit:id,name,symbol',
                'lines.taxRule:id,ulid,code,name,rate_percent,dpp_multiplier,tax_type',
            ])
            ->withCount('runs');

        CompanyQueryScope::apply($query, $companyId);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        foreach (['document_type', 'status', 'frequency'] as $filter) {
            $value = $request->validated($filter);

            if (is_string($value) && $value !== '') {
                $query->where($filter, $value);
            }
        }

        $search = $request->validated('search');

        if (is_string($search) && trim($search) !== '') {
            $term = '%' . addcslashes(trim($search), '%_\\') . '%';

            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('code', 'like', $term)
                    ->orWhere('name', 'like', $term)
                    ->orWhereHas('customer', fn (Builder $customerQuery) => $customerQuery->where('name', 'like', $term))
                    ->orWhereHas('supplier', fn (Builder $supplierQuery) => $supplierQuery->where('name', 'like', $term));
            });
        }

        $perPage = min(max((int) ($request->validated('per_page') ?? 15), 1), 100);

        return $query->orderByDesc('id')->paginate($perPage);
    }
}

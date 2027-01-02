<?php

namespace App\Actions\BlanketAgreements;

use App\Http\Requests\BlanketAgreements\IndexBlanketAgreementRequest;
use App\Models\BlanketPurchaseAgreement;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class IndexBlanketAgreementsAction
{
    public function execute(IndexBlanketAgreementRequest $request, ?int $companyId, ?int $branchId): LengthAwarePaginator
    {
        $query = BlanketPurchaseAgreement::query()
            ->with(['supplier:id,ulid,name,email', 'branch:id,name'])
            ->withCount('items');

        CompanyQueryScope::apply($query, $companyId);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $status = $request->validated('status');
        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $supplierId = $request->validated('supplier_id');
        if ($supplierId !== null && $supplierId !== '') {
            $query->where('supplier_id', (int) $supplierId);
        }

        $activeOn = $request->validated('active_on');
        if (is_string($activeOn) && $activeOn !== '') {
            $query->whereDate('start_date', '<=', $activeOn)
                ->whereDate('end_date', '>=', $activeOn);

            if (! is_string($status) || $status === '') {
                $query->where('status', BlanketPurchaseAgreement::STATUS_ACTIVE);
            }
        }

        $search = $request->validated('search');
        if (is_string($search) && trim($search) !== '') {
            $term = '%' . addcslashes(trim($search), '%_\\') . '%';
            $query->where(function ($builder) use ($term): void {
                $builder->where('number', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhereHas('supplier', fn ($supplierQuery) => $supplierQuery->where('name', 'like', $term));
            });
        }

        $perPage = min(max((int) ($request->validated('per_page') ?? 15), 1), 100);

        return $query->orderByDesc('id')->paginate($perPage);
    }
}

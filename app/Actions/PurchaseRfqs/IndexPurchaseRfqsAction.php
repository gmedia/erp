<?php

namespace App\Actions\PurchaseRfqs;

use App\Http\Requests\PurchaseRfqs\IndexPurchaseRfqRequest;
use App\Models\PurchaseRfq;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Daftar RFQ dengan filter status, pencarian, dan purchase_request_id.
 */
class IndexPurchaseRfqsAction
{
    public function execute(IndexPurchaseRfqRequest $request, ?int $branchId, int $companyId): LengthAwarePaginator
    {
        $query = PurchaseRfq::query()
            ->with([
                'branch:id,ulid,name',
                'purchaseRequest:id,ulid,pr_number,status',
                'awardedSupplier:id,ulid,name',
                'awardedPurchaseOrder:id,ulid,po_number,status',
                'creator:id,name',
                'updater:id,name',
            ])
            ->withCount(['items', 'suppliers', 'quotes']);

        CompanyQueryScope::apply($query, $companyId);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $status = $request->validated('status');

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $purchaseRequestId = $request->validated('purchase_request_id');

        if ($purchaseRequestId !== null && $purchaseRequestId !== '') {
            $query->where('purchase_request_id', (int) $purchaseRequestId);
        }

        $search = trim((string) ($request->validated('search') ?? ''));

        if ($search !== '') {
            $term = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('number', 'like', $term)->orWhere('title', 'like', $term);
            });
        }

        $perPage = (int) ($request->validated('per_page') ?? 15);

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(max(1, min(100, $perPage)));
    }
}

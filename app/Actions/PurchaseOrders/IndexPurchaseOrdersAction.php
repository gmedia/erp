<?php

namespace App\Actions\PurchaseOrders;

use App\Actions\Concerns\ExecutesConfiguredMappedIndexRequest;
use App\Actions\Concerns\TransactionMappedIndexConfigurations;
use App\Domain\PurchaseOrders\PurchaseOrderFilterService;
use App\Http\Requests\PurchaseOrders\IndexPurchaseOrderRequest;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class IndexPurchaseOrdersAction
{
    use ExecutesConfiguredMappedIndexRequest;

    public function __construct(
        private PurchaseOrderFilterService $filterService
    ) {}

    /**
     * @param  int|null  $allowedBranchId  null = tanpa batasan cabang (view_all_branches)
     */
    public function execute(IndexPurchaseOrderRequest $request, ?int $allowedBranchId = null, ?int $companyId = null): LengthAwarePaginator
    {
        return $this->executeConfiguredMappedIndexRequest(
            $request,
            $this->filterService,
            TransactionMappedIndexConfigurations::for('purchase_orders'),
            fn ($query) => $this->filterService->scopeToBranch($query, $allowedBranchId),
            $companyId,
        );
    }
}

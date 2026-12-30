<?php

namespace App\Actions\Products;

use App\Actions\Concerns\InteractsWithIndexRequest;
use App\Domain\Products\ProductFilterService;
use App\Http\Requests\Products\IndexProductRequest;
use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class IndexProductsAction
{
    use InteractsWithIndexRequest;

    public function __construct(
        private ProductFilterService $filterService
    ) {}

    public function execute(IndexProductRequest $request, ?int $companyId = null): LengthAwarePaginator
    {
        $query = Product::query()->with(['category', 'unit', 'branch', 'unitConversions.unit', 'variantGroup']);
        $this->scopeToCompany($query, $companyId);

        return $this->handleSearchOrPrimaryIndexRequest(
            $request,
            $query,
            $this->filterService,
            ['code', 'name', 'description'],
            ['product_category_id', 'unit_id', 'branch_id'],
            ['type', 'status', 'billing_model'],
            'created_at',
            [
                'id',
                'code',
                'name',
                'type',
                'category',
                'product_category_id',
                'unit_id',
                'cost',
                'selling_price',
                'status',
                'created_at',
                'updated_at',
            ],
        );
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\ProductCategories\ExportProductCategoriesAction;
use App\Actions\ProductCategories\IndexProductCategoriesAction;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\ProductCategories\ExportProductCategoryRequest;
use App\Http\Requests\ProductCategories\IndexProductCategoryRequest;
use App\Http\Requests\ProductCategories\StoreProductCategoryRequest;
use App\Http\Requests\ProductCategories\UpdateProductCategoryRequest;
use App\Http\Resources\ProductCategories\ProductCategoryCollection;
use App\Http\Resources\ProductCategories\ProductCategoryResource;
use App\Models\ProductCategory;
use App\Models\QcInspectionPlan;
use App\Models\WarehousePutawayRule;
use Illuminate\Http\JsonResponse;

/**
 * Controller for product category management operations.
 *
 * Handles CRUD operations and export functionality for product categories.
 */
class ProductCategoryController extends Controller
{
    /**
     * Display a listing of the product categories.
     *
     * Supports pagination, search filtering, and sorting.
     */
    public function index(IndexProductCategoryRequest $request): JsonResponse
    {
        $productCategories = (new IndexProductCategoriesAction)->execute($request);

        return (new ProductCategoryCollection($productCategories))->response();
    }

    /**
     * Store a newly created product category in storage.
     */
    public function store(StoreProductCategoryRequest $request): JsonResponse
    {
        $productCategory = ProductCategory::create($request->validated());

        return (new ProductCategoryResource($productCategory))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified product category.
     */
    public function show(ProductCategory $productCategory): JsonResponse
    {
        return (new ProductCategoryResource($productCategory))->response();
    }

    /**
     * Update the specified product category in storage.
     */
    public function update(UpdateProductCategoryRequest $request, ProductCategory $productCategory): JsonResponse
    {
        $productCategory->update($request->validated());

        return (new ProductCategoryResource($productCategory))->response();
    }

    /**
     * Remove the specified product category from storage.
     */
    public function destroy(ProductCategory $productCategory): JsonResponse
    {
        // FK qc_inspection_plans.product_category_id RESTRICT: 422 in-use, bukan 500.
        if (QcInspectionPlan::query()->where('product_category_id', $productCategory->id)->exists()) {
            throw ApiErrorException::translated(422, 'qc.product_category_in_use', 'qc_api.product_category_in_use');
        }

        // FK warehouse_putaway_rules.product_category_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (WarehousePutawayRule::query()->where('product_category_id', $productCategory->id)->exists()) {
            throw ApiErrorException::translated(
                422,
                'wms.product_category_has_putaway_rules',
                'wms_api.product_category_has_putaway_rules',
            );
        }

        return $this->destroyModel($productCategory);
    }

    /**
     * Export product categories to Excel based on filters.
     */
    public function export(ExportProductCategoryRequest $request): JsonResponse
    {
        return (new ExportProductCategoriesAction)->execute($request);
    }
}

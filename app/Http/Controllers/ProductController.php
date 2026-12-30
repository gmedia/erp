<?php

namespace App\Http\Controllers;

use App\Actions\Imports\DownloadImportTemplateAction;
use App\Actions\Products\ExportProductsAction;
use App\Actions\Products\ImportProductsAction;
use App\Actions\Products\IndexProductsAction;
use App\Actions\Products\SyncProductUnitConversionsAction;
use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
use App\Domain\Products\ProductFilterService;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\PersistsCustomFieldValues;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Concerns\ValidatesCustomFields;
use App\Http\Requests\Products\ExportProductRequest;
use App\Http\Requests\Products\ImportProductRequest;
use App\Http\Requests\Products\IndexProductRequest;
use App\Http\Requests\Products\StoreProductRequest;
use App\Http\Requests\Products\UpdateProductRequest;
use App\Http\Resources\Products\ProductCollection;
use App\Http\Resources\Products\ProductResource;
use App\Imports\ProductImport;
use App\Models\Product;
use App\Models\QcInspection;
use App\Models\QcInspectionPlan;
use App\Models\SubcontractComponentIssue;
use App\Models\SubcontractOrderItem;
use App\Models\WarehousePickTask;
use App\Models\WarehousePutawayRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Controller for product and service management operations.
 */
class ProductController extends Controller
{
    use PersistsCustomFieldValues;
    use ResolvesCompanyScope;

    /**
     * Display a listing of the products with filtering and sorting.
     */
    public function index(IndexProductRequest $request): JsonResponse
    {
        $products = (new IndexProductsAction(app(ProductFilterService::class)))->execute($request, $this->activeCompanyId($request));

        return (new ProductCollection($products))->response();
    }

    /**
     * Store a newly created product in storage.
     */
    public function store(StoreProductRequest $request, SyncProductUnitConversionsAction $syncUnits): JsonResponse
    {
        $validated = $request->validated();
        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $companyId = $this->stampActiveCompany($request, $validated);

        $conversions = Arr::pull($validated, 'unit_conversions', []);

        $product = DB::transaction(function () use ($request, $validated, $customFields, $companyId, $conversions, $syncUnits): Product {
            $product = Product::create($validated);
            $syncUnits->execute($product, $conversions);
            $this->persistCustomFields($request, $customFields, 'products', $product->id, $companyId);

            return $product;
        });

        return (new ProductResource($product->load(['unitConversions.unit', 'variantGroup'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified product.
     */
    public function show(Product $product): JsonResponse
    {
        $product->load(ProductResource::DETAIL_RELATIONS);

        return (new ProductResource($product))->response();
    }

    /**
     * Update the specified product in storage.
     */
    public function update(UpdateProductRequest $request, Product $product, SyncProductUnitConversionsAction $syncUnits): JsonResponse
    {
        $validated = $request->validated();
        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $companyId = $this->activeCompanyId($request);

        $conversions = Arr::pull($validated, 'unit_conversions');

        DB::transaction(function () use ($request, $product, $validated, $customFields, $companyId, $conversions, $syncUnits): void {
            $product->update($validated);

            if ($conversions !== null) {
                $syncUnits->execute($product, $conversions);
            }

            $this->persistCustomFields($request, $customFields, 'products', $product->id, $companyId);
        });

        return (new ProductResource($product->load(['unitConversions.unit', 'variantGroup'])))->response();
    }

    /**
     * Remove the specified product from storage.
     */
    public function destroy(Product $product): JsonResponse
    {
        // FK qc_inspection_plans/qc_inspections.product_id RESTRICT: 422 in-use, bukan 500.
        if (QcInspectionPlan::query()->where('product_id', $product->id)->exists()
            || QcInspection::query()->where('product_id', $product->id)->exists()) {
            throw ApiErrorException::translated(422, 'qc.product_in_use', 'qc_api.product_in_use');
        }

        // FK subcontract_order_items/subcontract_component_issues.product_id bersifat RESTRICT.
        if (
            SubcontractOrderItem::query()->where('product_id', $product->id)->exists()
            || SubcontractComponentIssue::query()->where('product_id', $product->id)->exists()
        ) {
            throw ApiErrorException::translated(422, 'manufacturing.product_in_use', 'manufacturing.product_has_subcontract_records');
        }

        // FK warehouse_putaway_rules.product_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (WarehousePutawayRule::query()->where('product_id', $product->id)->exists()) {
            throw ApiErrorException::translated(
                422,
                'wms.product_has_putaway_rules',
                'wms_api.product_has_putaway_rules',
            );
        }

        // FK tugas picking memakai RESTRICT: tolak dengan 422 in-use, bukan 500.
        if (WarehousePickTask::query()->where('product_id', $product->id)->exists()) {
            throw ApiErrorException::translated(422, 'wms.pick_wave_in_use', 'wms_api.pick_wave_in_use');
        }

        // FK RESTRICT lain (baris PO, penerimaan barang, produksi, POS, dll.) dijawab 422 via fallback destroyModel.
        return $this->destroyModel($product, 'product.in_use', 'product.cannot_delete_in_use');
    }

    /**
     * Export products to Excel based on filters.
     */
    public function export(ExportProductRequest $request): JsonResponse
    {
        return (new ExportProductsAction)->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    /**
     * Import products from an Excel or CSV file. Existing products are never overwritten.
     */
    public function import(
        ImportProductRequest $request,
        ConsumeImportSpreadsheetAction $consume,
        ImportProductsAction $action,
    ): JsonResponse {
        $companyId = $this->activeCompanyId($request);

        return response()->json($consume->executeFromRequest(
            $request,
            fn (UploadedFile $file): array => $action->execute($file, $companyId),
        ));
    }

    /**
     * Download the blank Excel template for {@see import()}.
     */
    public function importTemplate(DownloadImportTemplateAction $action): Response
    {
        return $action->execute(ProductImport::class, 'products-import-template.xlsx');
    }
}

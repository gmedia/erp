<?php

namespace App\Http\Controllers;

use App\Actions\Products\GenerateProductVariantsAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Products\ProductVariantRequest;
use App\Http\Resources\Products\ProductResource;
use App\Models\Product;
use Illuminate\Http\JsonResponse;

/**
 * Varian produk (#2254). Produk asal di route dijaga {@see ResolvesCompanyScope} sama seperti ProductController: produk
 * bersama tanpa perusahaan hanya bisa diubah dari perusahaan default.
 */
class ProductVariantController extends Controller
{
    use ResolvesCompanyScope;

    /**
     * Create the selected combinations that do not exist yet.
     */
    public function store(ProductVariantRequest $request, Product $product, GenerateProductVariantsAction $action): JsonResponse
    {
        $created = $action->create($product, $request->validated());

        return (new ProductResource($product->refresh()->load(ProductResource::DETAIL_RELATIONS)))
            ->additional(['meta' => ['created_count' => $created]])
            ->response()
            ->setStatusCode($created > 0 ? 201 : 200);
    }

    /**
     * Preview every combination with its suggested name and code. Nothing is saved.
     */
    public function preview(ProductVariantRequest $request, Product $product, GenerateProductVariantsAction $action): JsonResponse
    {
        return response()->json(['data' => $action->preview($product, $request->validated())]);
    }
}

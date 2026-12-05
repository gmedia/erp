<?php

namespace App\Http\Controllers;

use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Http\Requests\ProductPrices\StoreProductPriceRequest;
use App\Http\Requests\ProductPrices\UpdateProductPriceRequest;
use App\Http\Resources\ProductPriceResource;
use App\Models\Product;
use App\Models\ProductPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * CRUD harga V2 (volume tier, override cabang/kategori) dan resolver harga otomatis.
 */
class ProductPriceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $prices = ProductPrice::query()
            ->with(['product', 'customerCategory', 'branch'])
            ->when($request->integer('product_id'), fn ($q, $id) => $q->where('product_id', $id))
            ->when($request->integer('customer_category_id'), fn ($q, $id) => $q->where('customer_category_id', $id))
            ->when($request->integer('branch_id'), fn ($q, $id) => $q->where('branch_id', $id))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderBy('product_id')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate($perPage);

        return ProductPriceResource::collection($prices)->response();
    }

    public function store(StoreProductPriceRequest $request): JsonResponse
    {
        $price = ProductPrice::create($request->validated());

        return (new ProductPriceResource($price->load(['product', 'customerCategory', 'branch'])))
            ->response()
            ->setStatusCode(201);
    }

    public function show(ProductPrice $productPrice): JsonResponse
    {
        return (new ProductPriceResource($productPrice->load(['product', 'customerCategory', 'branch'])))
            ->response();
    }

    public function update(UpdateProductPriceRequest $request, ProductPrice $productPrice): JsonResponse
    {
        $productPrice->update($request->validated());

        return (new ProductPriceResource($productPrice->load(['product', 'customerCategory', 'branch'])))
            ->response();
    }

    public function destroy(ProductPrice $productPrice): JsonResponse
    {
        return $this->destroyModel($productPrice);
    }

    /**
     * Resolve harga satuan untuk kombinasi produk, kategori pelanggan, cabang, tanggal, dan qty.
     */
    public function resolve(Request $request, ResolveProductPriceAction $action): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'customer_category_id' => ['nullable', 'integer', 'exists:customer_categories,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'transaction_date' => ['nullable', 'date'],
            'quantity' => ['nullable', 'numeric', 'min:0'],
        ]);

        $product = Product::query()->findOrFail($validated['product_id']);

        $result = $action->execute(
            product: $product,
            customerCategoryId: $validated['customer_category_id'] ?? null,
            branchId: $validated['branch_id'] ?? null,
            transactionDate: Carbon::parse($validated['transaction_date'] ?? now()),
            quantity: (string) ($validated['quantity'] ?? '1'),
        );

        return response()->json(['data' => $result]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\Imports\DownloadImportTemplateAction;
use App\Actions\ProductPrices\ImportProductPricesAction;
use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\ProductPrices\ImportProductPriceRequest;
use App\Http\Requests\ProductPrices\StoreProductPriceRequest;
use App\Http\Requests\ProductPrices\UpdateProductPriceRequest;
use App\Http\Resources\ProductPriceResource;
use App\Imports\ProductPriceImport;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Services\Inventory\ProductUnitFactorResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

/**
 * CRUD harga V2 (volume tier, override cabang/kategori) dan resolver harga otomatis.
 *
 * Otorisasi cabang (ResolvesBranchScope + EnforcesBranchRecordScope):
 * - User ber-scope cabang hanya melihat dan mengelola baris cabangnya sendiri.
 * - Baris global (branch_id null) dan cabang lain tidak boleh diubah user ber-scope.
 * - User `view_all_branches` atau tanpa cabang tetap mengelola semua cabang dan aturan global.
 *
 * Semuanya di dalam perusahaan aktif (ResolvesCompanyScope), termasuk baris global.
 */
class ProductPriceController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchScope(null);

        $prices = ProductPrice::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $this->activeCompanyId($request)))
            ->with(['product', 'customerCategory', 'branch'])
            ->when($request->filled('id'), fn ($q) => $q->whereKey($request->integer('id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . addcslashes((string) $request->string('search'), '%_\\') . '%';

                $q->where(function ($inner) use ($term) {
                    $inner->whereHas('product', fn ($p) => $p->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('customerCategory', fn ($c) => $c->where('name', 'like', $term));
                });
            })
            ->when($request->integer('product_id'), fn ($q, $id) => $q->where('product_id', $id))
            ->when($request->integer('customer_category_id'), fn ($q, $id) => $q->where('customer_category_id', $id))
            ->when($scopedBranchId !== null, fn ($q) => $q->where(function ($inner) use ($scopedBranchId) {
                $inner->whereNull('branch_id')->orWhere('branch_id', $scopedBranchId);
            }))
            ->when($scopedBranchId === null ? $request->integer('branch_id') : null, fn ($q, $id) => $q->where('branch_id', $id))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderBy('product_id')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate($perPage);

        return ProductPriceResource::collection($prices)->response();
    }

    public function store(StoreProductPriceRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->ensureProductPriceBranchWritable($validated['branch_id'] ?? null);

        $price = ProductPrice::create($validated);
        $price->refresh();

        return (new ProductPriceResource($price->load(['product', 'customerCategory', 'branch'])))
            ->response()
            ->setStatusCode(201);
    }

    public function show(ProductPrice $productPrice): JsonResponse
    {
        $this->abortIfOtherBranchRecord($productPrice);

        return (new ProductPriceResource($productPrice->load(['product', 'customerCategory', 'branch'])))
            ->response();
    }

    public function update(UpdateProductPriceRequest $request, ProductPrice $productPrice): JsonResponse
    {
        $this->abortIfOtherBranchRecord($productPrice);
        $this->ensureProductPriceBranchWritable($productPrice->branch_id);

        $validated = $request->validated();
        if (array_key_exists('branch_id', $validated)) {
            $this->ensureProductPriceBranchWritable($validated['branch_id']);
        }

        $productPrice->update($validated);

        return (new ProductPriceResource($productPrice->load(['product', 'customerCategory', 'branch'])))
            ->response();
    }

    public function destroy(ProductPrice $productPrice): JsonResponse
    {
        $this->abortIfOtherBranchRecord($productPrice);
        $this->ensureProductPriceBranchWritable($productPrice->branch_id);

        return $this->destroyModel($productPrice);
    }

    /**
     * Resolve harga satuan untuk kombinasi produk, kategori pelanggan, cabang, tanggal, dan qty.
     * Dengan `unit_id`, qty dan harga memakai satuan itu; tanpa `unit_id`, memakai satuan stok.
     */
    public function resolve(Request $request, ResolveProductPriceAction $action, ProductUnitFactorResolver $unitFactors): JsonResponse
    {
        // Middleware hanya memeriksa payload tulis; di endpoint baca ini id datang dari query.
        $this->ensurePayloadInCompanyScope($request, $request->all());

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'customer_category_id' => ['nullable', 'integer', 'exists:customer_categories,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'transaction_date' => ['nullable', 'date'],
            'quantity' => ['nullable', 'numeric', 'min:0.01'],
            'unit_id' => ['nullable', 'integer', 'exists:units,id'],
        ]);

        $product = Product::query()->findOrFail((int) $validated['product_id']);

        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId !== null) {
            // User ber-scope: cabang kosong -> cabangnya sendiri; cabang lain -> 403.
            $this->ensureTargetBranchAllowed($requestedBranchId, $scopedBranchId);
            $branchId = $scopedBranchId;
        } else {
            $branchId = $requestedBranchId;
        }

        $result = $action->execute(
            product: $product,
            customerCategoryId: isset($validated['customer_category_id']) ? (int) $validated['customer_category_id'] : null,
            branchId: $branchId,
            transactionDate: Carbon::parse($validated['transaction_date'] ?? now()),
            quantity: (string) ($validated['quantity'] ?? '1'),
            conversionFactor: $unitFactors->forItems([$validated])[0],
        );

        return response()->json(['data' => $result]);
    }

    /**
     * Import prices from an Excel or CSV file. Existing prices are never overwritten.
     */
    public function import(
        ImportProductPriceRequest $request,
        ConsumeImportSpreadsheetAction $consume,
        ImportProductPricesAction $action,
    ): JsonResponse {
        $companyId = $this->activeCompanyId($request);
        $writableBranchId = $this->resolveBranchScope(null);

        return response()->json($consume->executeFromRequest(
            $request,
            fn (UploadedFile $file): array => $action->execute($file, $companyId, $writableBranchId),
        ));
    }

    /**
     * Download the blank Excel template for {@see import()}.
     */
    public function importTemplate(DownloadImportTemplateAction $action): Response
    {
        return $action->execute(ProductPriceImport::class, 'product-prices-import-template.xlsx');
    }

    protected function payloadReferences(): array
    {
        return [
            'product_id' => Product::class,
        ];
    }

    /**
     * Baris cabang lain disembunyikan (404). Baris global (branch_id null) tetap terlihat.
     */
    private function abortIfOtherBranchRecord(ProductPrice $productPrice): void
    {
        if ($productPrice->branch_id !== null) {
            $this->ensureRecordInAllowedBranch($productPrice->branch_id, $this->resolveBranchScope(null));
        }
    }

    /**
     * Pastikan user boleh menulis baris harga untuk cabang target.
     * User ber-scope: hanya cabang sendiri (baris global / cabang lain -> 403).
     * User tanpa scope: bebas.
     *
     * @throws AuthorizationException
     */
    private function ensureProductPriceBranchWritable(?int $targetBranchId): void
    {
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId === null) {
            return;
        }

        if ($targetBranchId !== $allowedBranchId) {
            throw new AuthorizationException;
        }
    }
}

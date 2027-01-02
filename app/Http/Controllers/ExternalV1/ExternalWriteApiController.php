<?php

namespace App\Http\Controllers\ExternalV1;

use App\Actions\SalesOrders\StoreSalesOrderAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\ExternalV1\Concerns\FormatsExternalApiResponses;
use App\Http\Controllers\ExternalV1\Concerns\ReadsExternalApiRequests;
use App\Http\Requests\ExternalV1\StoreExternalProductRequest;
use App\Http\Requests\ExternalV1\StoreExternalSalesOrderRequest;
use App\Http\Requests\ExternalV1\UpdateExternalProductRequest;
use App\Models\ApiKey;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Unit;
use App\Support\Accounting\BcMath;
use App\Support\ApiKeys\ExternalOpenApiSchema;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Endpoint tulis API eksternal v1 (Issue #2306).
 *
 * - Scope opt-in `products:write` dan `sales_orders:write`; kunci lama tetap baca-saja.
 * - Semua data dipaksa ke `api_key.company_id`; rujukan milik perusahaan lain ditolak 403
 *   `company.scope_forbidden`, record rute milik perusahaan lain dijawab 404 seragam.
 * - Kunci yang terikat cabang hanya boleh menulis untuk cabangnya (`external_api.branch_forbidden`).
 * - Pesanan penjualan selalu draft; tidak pernah mengonfirmasi, memposting jurnal, atau memotong stok.
 * - Nominal dihitung dengan BCMath (tanpa float) lewat aksi penjualan yang sudah ada.
 */
class ExternalWriteApiController extends Controller
{
    use FormatsExternalApiResponses;
    use ReadsExternalApiRequests;

    #[OpenApiResponse(status: 201, description: 'Produk baru dibuat di perusahaan API key.', type: ExternalOpenApiSchema::PRODUCTS_DETAIL)]
    public function storeProduct(StoreExternalProductRequest $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $validated = $request->validated();

        $this->assertCompanyIdAllowed($apiKey, $validated['company_id'] ?? null);
        $branchId = $this->resolveProductBranch($apiKey, $validated['branch_id'] ?? null);
        $category = $this->resolveCategory($apiKey, $validated);
        $unit = $this->resolveUnit($apiKey, $validated);
        $code = trim((string) $validated['code']);
        $this->assertProductCodeAvailable($apiKey, $code);

        $product = Product::query()->create([
            'company_id' => (int) $apiKey->company_id,
            'branch_id' => $branchId,
            'code' => $code,
            'name' => trim((string) $validated['name']),
            'description' => $validated['description'] ?? null,
            'type' => (string) ($validated['type'] ?? 'finished_good'),
            'product_category_id' => $category->id,
            'unit_id' => $unit->id,
            'cost' => $this->decimal($validated['cost'] ?? '0', 2),
            'selling_price' => $this->decimal($validated['selling_price'] ?? '0', 2),
            'billing_model' => (string) ($validated['billing_model'] ?? 'one_time'),
            'status' => $this->statusFor($validated, 'active'),
            'notes' => $validated['notes'] ?? null,
        ]);

        $product->load(['category:id,name', 'unit:id,name']);

        return response()->json(['data' => $this->productRow($apiKey, $product)], 201);
    }

    #[OpenApiResponse(status: 200, description: 'Produk diperbarui pada field non-akuntansi aman.', type: ExternalOpenApiSchema::PRODUCTS_DETAIL)]
    public function updateProduct(UpdateExternalProductRequest $request, string $code): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $validated = $request->validated();

        $this->assertCompanyIdAllowed($apiKey, $validated['company_id'] ?? null);
        $product = $this->findProductForWrite($apiKey, $code);

        $attributes = [];

        if (array_key_exists('name', $validated)) {
            $attributes['name'] = trim((string) $validated['name']);
        }

        if (array_key_exists('description', $validated)) {
            $attributes['description'] = $validated['description'];
        }

        if (array_key_exists('selling_price', $validated)) {
            $attributes['selling_price'] = $this->decimal($validated['selling_price'], 2);
        }

        if (array_key_exists('status', $validated)) {
            $attributes['status'] = (string) $validated['status'];
        } elseif (array_key_exists('is_active', $validated)) {
            $attributes['status'] = $validated['is_active'] ? 'active' : 'inactive';
        }

        if ($attributes !== []) {
            $product->update($attributes);
        }

        $product->load(['category:id,name', 'unit:id,name']);

        return response()->json(['data' => $this->productRow($apiKey, $product)]);
    }

    #[OpenApiResponse(status: 201, description: 'Pesanan penjualan draft dibuat (tanpa konfirmasi/jurnal/stok).', type: ExternalOpenApiSchema::SALES_ORDERS_DETAIL)]
    public function storeSalesOrder(StoreExternalSalesOrderRequest $request, StoreSalesOrderAction $action): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $validated = $request->validated();

        $this->assertCompanyIdAllowed($apiKey, $validated['company_id'] ?? null);
        $branchId = $this->resolveSalesOrderBranch($apiKey, $validated['branch_id'] ?? null);
        $customer = $this->resolveCustomer($apiKey, $validated);

        if ($apiKey->branch_id !== null && (int) $customer->branch_id !== (int) $apiKey->branch_id) {
            throw ApiErrorException::translated(403, 'external_api.branch_forbidden', 'external_api.branch_forbidden');
        }

        $orderDate = isset($validated['order_date'])
            ? Carbon::parse((string) $validated['order_date'])
            : Carbon::today();
        $expectedDelivery = isset($validated['expected_delivery_date'])
            ? Carbon::parse((string) $validated['expected_delivery_date'])
            : null;

        if ($expectedDelivery !== null && $expectedDelivery->lt($orderDate)) {
            throw ValidationException::withMessages([
                'expected_delivery_date' => [__('external_api.validation.after_or_equal', [
                    'attribute' => 'expected_delivery_date',
                    'date' => $orderDate->toDateString(),
                ])],
            ]);
        }

        $productCodes = [];

        foreach ($validated['items'] as $row) {
            $productCodes[] = trim((string) $row['product_code']);
        }

        $productsByCode = $this->loadOrderProductsByCode($apiKey, $productCodes);
        $foreignProductCodes = $this->loadForeignOrderProductCodes($productCodes, $productsByCode);
        $items = [];

        foreach ($validated['items'] as $index => $row) {
            $code = trim((string) $row['product_code']);
            $product = $this->resolveProductForOrder(
                $productsByCode[strtolower($code)] ?? null,
                isset($foreignProductCodes[strtolower($code)]),
            );

            if ($apiKey->branch_id !== null && $product->branch_id !== null
                && (int) $product->branch_id !== (int) $apiKey->branch_id) {
                throw ApiErrorException::translated(403, 'external_api.branch_forbidden', 'external_api.branch_forbidden');
            }

            $unitPrice = array_key_exists('unit_price', $row) && $row['unit_price'] !== null
                ? $this->decimal($row['unit_price'], 2)
                : $this->decimal((string) $product->selling_price, 2);

            $items[] = [
                'product_id' => $product->id,
                'item_type' => $product->type === 'service'
                    ? SalesOrderItem::ITEM_TYPE_SERVICE
                    : SalesOrderItem::ITEM_TYPE_STOCKABLE,
                'unit_id' => null,
                'description' => (string) ($row['description'] ?? $product->name),
                'quantity' => $this->decimal($row['quantity'], 2),
                'unit_price' => $unitPrice,
                'price_source' => SalesOrderItem::PRICE_SOURCE_MANUAL_OVERRIDE,
                'discount_percent' => $this->decimal($row['discount_percent'] ?? '0', 2),
                'is_tax_inclusive' => false,
                'sort_order' => (int) $index,
            ];
        }

        $order = $action->execute([
            'company_id' => (int) $apiKey->company_id,
            'branch_id' => $branchId,
            'customer_id' => $customer->id,
            'order_date' => $orderDate->toDateString(),
            'expected_delivery_date' => $expectedDelivery?->toDateString(),
            'billing_mode' => SalesOrder::BILLING_MODE_STANDARD,
            'currency' => 'IDR',
            'notes' => $validated['notes'] ?? null,
        ], $items, [], null);

        $order->load('branch:id,name');

        return response()->json(['data' => $this->salesOrderRow($apiKey, $order)], 201);
    }

    private function assertCompanyIdAllowed(ApiKey $apiKey, mixed $companyId): void
    {
        if ($companyId === null || $companyId === '') {
            return;
        }

        if ((int) $companyId !== (int) $apiKey->company_id) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }

    private function resolveProductBranch(ApiKey $apiKey, mixed $branchId): ?int
    {
        if ($branchId === null || $branchId === '') {
            return $apiKey->branch_id !== null ? (int) $apiKey->branch_id : null;
        }

        $requested = (int) $branchId;

        if ($apiKey->branch_id !== null && $requested !== (int) $apiKey->branch_id) {
            throw ApiErrorException::translated(403, 'external_api.branch_forbidden', 'external_api.branch_forbidden');
        }

        return $this->assertBranchInCompany($apiKey, $requested);
    }

    private function resolveSalesOrderBranch(ApiKey $apiKey, mixed $branchId): int
    {
        if ($branchId === null || $branchId === '') {
            if ($apiKey->branch_id !== null) {
                return (int) $apiKey->branch_id;
            }

            throw ValidationException::withMessages([
                'branch_id' => [__('external_api.validation.required', ['attribute' => 'branch_id'])],
            ]);
        }

        $requested = (int) $branchId;

        if ($apiKey->branch_id !== null && $requested !== (int) $apiKey->branch_id) {
            throw ApiErrorException::translated(403, 'external_api.branch_forbidden', 'external_api.branch_forbidden');
        }

        return $this->assertBranchInCompany($apiKey, $requested);
    }

    private function assertBranchInCompany(ApiKey $apiKey, int $branchId): int
    {
        $branch = Branch::query()->find($branchId);

        if ($branch === null) {
            throw ValidationException::withMessages([
                'branch_id' => [__('external_api.validation.exists', ['attribute' => 'branch_id'])],
            ]);
        }

        if ((int) $branch->company_id !== (int) $apiKey->company_id) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return $branchId;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function resolveCategory(ApiKey $apiKey, array $validated): ProductCategory
    {
        $id = $validated['product_category_id'] ?? null;

        if ($id !== null) {
            $category = ProductCategory::query()->find((int) $id);

            if ($category === null) {
                throw ValidationException::withMessages([
                    'product_category_id' => [__('external_api.validation.exists', ['attribute' => 'product_category_id'])],
                ]);
            }

            $this->assertReferenceCompany($category->company_id, $apiKey);

            return $category;
        }

        $needle = trim((string) ($validated['category_code'] ?? ''));
        $candidates = ProductCategory::query()->where('code', $needle)->orderBy('id')->get();

        if ($candidates->isEmpty()) {
            $candidates = ProductCategory::query()->where('ulid', strtolower($needle))->orderBy('id')->get();
        }

        if ($candidates->isEmpty()) {
            $candidates = ProductCategory::query()->where('name', $needle)->orderBy('id')->get();
        }

        if ($candidates->isEmpty()) {
            throw ValidationException::withMessages([
                'category_code' => [__('external_api.validation.exists', ['attribute' => 'category_code'])],
            ]);
        }

        $visible = $candidates->first(fn (ProductCategory $category): bool => $category->company_id === null
            || (int) $category->company_id === (int) $apiKey->company_id);

        if ($visible === null) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return $visible;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function resolveUnit(ApiKey $apiKey, array $validated): Unit
    {
        $id = $validated['unit_id'] ?? null;

        if ($id !== null) {
            $unit = Unit::query()->find((int) $id);

            if ($unit === null) {
                throw ValidationException::withMessages([
                    'unit_id' => [__('external_api.validation.exists', ['attribute' => 'unit_id'])],
                ]);
            }

            $this->assertReferenceCompany($unit->company_id, $apiKey);

            return $unit;
        }

        $needle = trim((string) ($validated['unit_code'] ?? ''));
        $candidates = Unit::query()->where('code', $needle)->orderBy('id')->get();

        if ($candidates->isEmpty()) {
            $candidates = Unit::query()->where('ulid', strtolower($needle))->orderBy('id')->get();
        }

        if ($candidates->isEmpty()) {
            $candidates = Unit::query()->where('symbol', $needle)->orderBy('id')->get();
        }

        if ($candidates->isEmpty()) {
            $candidates = Unit::query()->where('name', $needle)->orderBy('id')->get();
        }

        if ($candidates->isEmpty()) {
            throw ValidationException::withMessages([
                'unit_code' => [__('external_api.validation.exists', ['attribute' => 'unit_code'])],
            ]);
        }

        $visible = $candidates->first(fn (Unit $unit): bool => $unit->company_id === null
            || (int) $unit->company_id === (int) $apiKey->company_id);

        if ($visible === null) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return $visible;
    }

    private function assertReferenceCompany(?int $companyId, ApiKey $apiKey): void
    {
        if ($companyId !== null && (int) $companyId !== (int) $apiKey->company_id) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }

    private function assertProductCodeAvailable(ApiKey $apiKey, string $code): void
    {
        $exists = Product::query()
            ->where('code', $code)
            ->where(fn ($query) => $query->where('company_id', $apiKey->company_id)->orWhereNull('company_id'))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'code' => [__('external_api.validation.unique', ['attribute' => 'code'])],
            ]);
        }
    }

    private function findProductForWrite(ApiKey $apiKey, string $code): Product
    {
        $query = Product::query()
            ->where('company_id', $apiKey->company_id)
            ->where('code', $code);

        if ($apiKey->branch_id !== null) {
            $query->where(fn ($branchQuery) => $branchQuery
                ->where('branch_id', $apiKey->branch_id)
                ->orWhereNull('branch_id'));
        }

        $product = $query->first();

        if ($product === null) {
            throw new NotFoundHttpException;
        }

        return $product;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function resolveCustomer(ApiKey $apiKey, array $validated): Customer
    {
        $ulid = isset($validated['customer_ulid']) ? strtolower(trim((string) $validated['customer_ulid'])) : '';

        if ($ulid !== '') {
            $customer = Customer::query()->where('ulid', $ulid)->first();

            if ($customer === null) {
                throw ApiErrorException::translated(404, 'external_api.reference_not_found', 'external_api.reference_not_found');
            }

            if (! $this->customerBelongsToCompany($customer, $apiKey)) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }

            return $customer;
        }

        $code = trim((string) ($validated['customer_code'] ?? ''));
        $candidates = Customer::query()->where('code', $code)->orderBy('id')->get();

        if ($candidates->isEmpty()) {
            throw ApiErrorException::translated(404, 'external_api.reference_not_found', 'external_api.reference_not_found');
        }

        $visible = $candidates
            ->filter(fn (Customer $customer): bool => $this->customerBelongsToCompany($customer, $apiKey))
            ->values();

        if ($visible->count() > 1) {
            throw ApiErrorException::translated(422, 'external_api.ambiguous_customer_code', 'external_api.ambiguous_customer_code');
        }

        $customer = $visible->first();

        if ($customer === null) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return $customer;
    }

    private function customerBelongsToCompany(Customer $customer, ApiKey $apiKey): bool
    {
        $companyId = (int) $apiKey->company_id;

        if ($customer->company_id === null) {
            return (int) app(CompanyScopeResolver::class)->defaultCompanyId() === $companyId;
        }

        return (int) $customer->company_id === $companyId;
    }

    /**
     * @param  list<string>  $codes
     * @return array<string, Product>
     */
    private function loadOrderProductsByCode(ApiKey $apiKey, array $codes): array
    {
        $uniqueCodes = array_values(array_unique($codes));

        if ($uniqueCodes === []) {
            return [];
        }

        $products = Product::query()
            ->where('company_id', $apiKey->company_id)
            ->whereIn('code', $uniqueCodes)
            ->orderBy('id')
            ->get(['id', 'company_id', 'branch_id', 'code', 'name', 'type', 'selling_price']);

        $productsByCode = [];

        foreach ($products as $product) {
            $productsByCode[strtolower(trim((string) $product->code))] ??= $product;
        }

        return $productsByCode;
    }

    /**
     * Codes not found in the API key company may still exist elsewhere and must answer 403, not 404.
     *
     * @param  list<string>  $codes
     * @param  array<string, Product>  $productsByCode
     * @return array<string, true>
     */
    private function loadForeignOrderProductCodes(array $codes, array $productsByCode): array
    {
        $missingCodes = [];

        foreach (array_unique($codes) as $code) {
            if (! isset($productsByCode[strtolower($code)])) {
                $missingCodes[] = $code;
            }
        }

        if ($missingCodes === []) {
            return [];
        }

        $foreignCodes = Product::query()
            ->whereIn('code', $missingCodes)
            ->pluck('code')
            ->map(static fn (mixed $code): string => strtolower(trim((string) $code)))
            ->unique()
            ->all();

        return array_fill_keys($foreignCodes, true);
    }

    private function resolveProductForOrder(?Product $product, bool $existsOutsideCompany): Product
    {
        if ($product !== null) {
            return $product;
        }

        if ($existsOutsideCompany) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        throw ApiErrorException::translated(404, 'external_api.reference_not_found', 'external_api.reference_not_found');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function statusFor(array $validated, string $default): string
    {
        if (isset($validated['status'])) {
            return (string) $validated['status'];
        }

        if (array_key_exists('is_active', $validated)) {
            return $validated['is_active'] ? 'active' : 'inactive';
        }

        return $default;
    }

    private function decimal(mixed $value, int $scale): string
    {
        $normalized = BcMath::normalizeDecimalString($value);

        if ($normalized === null) {
            throw ValidationException::withMessages([
                'amount' => [__('external_api.validation.numeric', ['attribute' => 'amount'])],
            ]);
        }

        return bcadd($normalized, '0', $scale);
    }
}

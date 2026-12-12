<?php

namespace App\Http\Controllers;

use App\Actions\Wms\RecommendPutawayBinsAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Wms\PutawayRecommendationRequest;
use App\Http\Requests\Wms\WarehousePutawayRuleRequest;
use App\Http\Resources\Wms\PutawayRecommendationResource;
use App\Http\Resources\Wms\WarehousePutawayRuleResource;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\Warehouse;
use App\Models\WarehousePutawayRule;
use App\Models\WarehouseZone;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * CRUD aturan directed putaway dan rekomendasi bin (T5C1-PR2, #1310).
 *
 * Semua record dikunci ke perusahaan aktif dan cabang gudangnya. Record lintas perusahaan
 * atau lintas cabang -> 404 (anti-IDOR); FK payload lintas gudang/perusahaan -> 422.
 * Rekomendasi dihitung real-time oleh RecommendPutawayBinsAction (BCMath, tanpa state).
 */
class WarehousePutawayRuleController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(WarehousePutawayRuleRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->allowedBranchId();

        $query = WarehousePutawayRule::query()->where('company_id', $companyId);

        if ($allowedBranchId !== null) {
            $query->whereHas('warehouse', fn (Builder $warehouse) => $warehouse->where('branch_id', $allowedBranchId));
        }

        $query->when(
            $validated['warehouse_id'] ?? null,
            fn (Builder $builder, mixed $id) => $builder->where('warehouse_id', (int) $id),
        );

        $query->when(
            $validated['product_id'] ?? null,
            fn (Builder $builder, mixed $id) => $builder->where('product_id', (int) $id),
        );

        $query->when(
            $validated['product_category_id'] ?? null,
            fn (Builder $builder, mixed $id) => $builder->where('product_category_id', (int) $id),
        );

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $query->where('is_active', (bool) $validated['is_active']);
        }

        $query->when($validated['search'] ?? null, function (Builder $builder, mixed $search): void {
            $builder->where('name', 'like', '%' . $search . '%');
        });

        $perPage = (int) ($validated['per_page'] ?? 50);

        return WarehousePutawayRuleResource::collection(
            $query->orderBy('priority')->orderBy('id')->paginate($perPage),
        )->response();
    }

    public function store(WarehousePutawayRuleRequest $request): JsonResponse
    {
        $payload = $this->preparePayload($request);
        $rule = WarehousePutawayRule::query()->create($payload);
        $rule->refresh()->load($this->relations());

        return (new WarehousePutawayRuleResource($rule))->response()->setStatusCode(201);
    }

    public function show(Request $request, WarehousePutawayRule $warehousePutawayRule): JsonResponse
    {
        $this->ensureRecordAccessible($request, $warehousePutawayRule);
        $warehousePutawayRule->load($this->relations());

        return (new WarehousePutawayRuleResource($warehousePutawayRule))->response();
    }

    public function update(WarehousePutawayRuleRequest $request, WarehousePutawayRule $warehousePutawayRule): JsonResponse
    {
        $this->ensureRecordAccessible($request, $warehousePutawayRule);

        $warehousePutawayRule->update($this->preparePayload($request, $warehousePutawayRule));
        $warehousePutawayRule->load($this->relations());

        return (new WarehousePutawayRuleResource($warehousePutawayRule))->response();
    }

    public function destroy(Request $request, WarehousePutawayRule $warehousePutawayRule): JsonResponse
    {
        $this->ensureRecordAccessible($request, $warehousePutawayRule);

        return $this->destroyModel($warehousePutawayRule);
    }

    public function recommend(PutawayRecommendationRequest $request, Warehouse $warehouse): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $this->ensureWarehouseReadable($request, $warehouse, $companyId);

        $validated = $request->validated();
        $product = Product::query()
            ->visibleToCompany($companyId)
            ->whereKey((int) $validated['product_id'])
            ->first();

        if ($product === null) {
            throw new NotFoundHttpException;
        }

        $productLotId = isset($validated['product_lot_id']) ? (int) $validated['product_lot_id'] : null;

        if ($productLotId !== null && ! $this->lotBelongsToProductWarehouse($productLotId, $product->id, $warehouse->id)) {
            throw ApiErrorException::translated(422, 'wms.putaway_lot_mismatch', 'wms.putaway_lot_mismatch');
        }

        $recommendations = app(RecommendPutawayBinsAction::class)->execute(
            companyId: $companyId,
            warehouse: $warehouse,
            product: $product,
            quantity: (string) $validated['quantity'],
            productLotId: $productLotId,
            unitWeightKg: isset($validated['unit_weight_kg']) ? (string) $validated['unit_weight_kg'] : null,
            unitVolumeM3: isset($validated['unit_volume_m3']) ? (string) $validated['unit_volume_m3'] : null,
            limit: (int) ($validated['limit'] ?? 10),
        );

        return (new PutawayRecommendationResource([
            'warehouse' => $warehouse,
            'product' => $product,
            'quantity' => (string) $validated['quantity'],
            'recommendations' => $recommendations,
        ]))->response();
    }

    /**
     * Aturan lintas perusahaan disamarkan sebagai 404 (bukan 403) sebelum FormRequest validasi.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Scope payload FK ditegakkan di `preparePayload`/`ensureWarehouseReadable` (404) dan
     * `assertTargetZoneScope`/`assertProductCategoryScope` (422), bukan 403 generik, agar gudang
     * yang tidak ada dan gudang perusahaan lain menghasilkan respons yang sama (anti existence-oracle).
     *
     * @param  array<string, mixed>  $validated
     */
    private function ensurePayloadInCompanyScope(Request $request, array $validated): void
    {
        // Intentionally empty. Scope payload ditangani controller dengan 404/422 terlokalisasi.
    }

    /**
     * @return array<string, mixed>
     */
    private function preparePayload(WarehousePutawayRuleRequest $request, ?WarehousePutawayRule $current = null): array
    {
        $data = $request->validated();
        $warehouseId = (int) ($data['warehouse_id'] ?? $current?->getAttribute('warehouse_id'));
        $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'company_id', 'branch_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        $this->ensureWarehouseReadable($request, $warehouse, $this->activeCompanyId($request));

        $data['company_id'] = $this->warehouseCompanyId((int) $warehouse->getKey()) ?? $this->activeCompanyId($request);
        $this->assertTargetZoneScope($data, $warehouse, $current, (int) $data['company_id']);
        $this->assertProductCategoryScope($data, $current, (int) $data['company_id']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertTargetZoneScope(
        array $data,
        Warehouse $warehouse,
        ?WarehousePutawayRule $current,
        int $companyId,
    ): void {
        $zoneId = array_key_exists('target_zone_id', $data)
            ? $data['target_zone_id']
            : $current?->getAttribute('target_zone_id');

        if ($zoneId === null || $zoneId === '') {
            return;
        }

        $zone = WarehouseZone::query()->whereKey((int) $zoneId)->first(['id', 'company_id', 'warehouse_id']);

        // Zona yang tidak ada dan zona milik perusahaan/gudang lain menghasilkan 422 identik
        // (anti existence-oracle), bukan 404 yang membedakan keberadaan baris.
        if ($zone === null || (int) $zone->warehouse_id !== (int) $warehouse->id || (int) $zone->company_id !== $companyId) {
            throw $this->scopeMismatch();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertProductCategoryScope(array $data, ?WarehousePutawayRule $current, int $companyId): void
    {
        // PUT parsial: pakai nilai efektif (payload bila ada, selain itu nilai tersimpan) agar produk
        // dan kategori selalu konsisten setelah update, meski hanya salah satu field yang dikirim.
        $productId = array_key_exists('product_id', $data)
            ? $data['product_id']
            : $current?->getAttribute('product_id');

        $categoryId = array_key_exists('product_category_id', $data)
            ? $data['product_category_id']
            : $current?->getAttribute('product_category_id');

        if ($categoryId !== null && $categoryId !== '' && ! ProductCategory::query()->whereKey((int) $categoryId)->exists()) {
            throw $this->scopeMismatch();
        }

        if ($productId === null || $productId === '') {
            return;
        }

        // Kepemilikan/keberadaan produk divalidasi terpisah dari kategori: tanpa ini, payload
        // `product_id` milik perusahaan lain dengan `product_category_id` kosong lolos (IDOR antar-tenant).
        $product = Product::query()
            ->visibleToCompany($companyId)
            ->whereKey((int) $productId)
            ->first(['id', 'product_category_id']);

        if ($product === null) {
            throw $this->scopeMismatch();
        }

        if ($categoryId === null || $categoryId === '') {
            return;
        }

        // `getAttribute` mengembalikan tipe mentah kolom (mixed), bukan tipe properti model yang
        // diasumsikan non-null oleh PHPStan; kolom ini memang nullable di database.
        $productCategoryId = $product->getAttribute('product_category_id');

        if ($productCategoryId === null || (int) $productCategoryId !== (int) $categoryId) {
            throw $this->scopeMismatch();
        }
    }

    private function ensureRecordAccessible(Request $request, WarehousePutawayRule $rule): void
    {
        if ((int) $rule->company_id !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }

        $warehouse = Warehouse::query()->whereKey($rule->warehouse_id)->first(['id', 'branch_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        $this->ensureWarehouseReadable($request, $warehouse, (int) $rule->company_id);
    }

    private function ensureWarehouseReadable(Request $request, Warehouse $warehouse, int $companyId): void
    {
        $warehouseCompanyId = $this->warehouseCompanyId((int) $warehouse->getKey());

        if ($warehouseCompanyId !== null && $warehouseCompanyId !== $companyId) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->allowedBranchId();

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function lotBelongsToProductWarehouse(int $productLotId, int $productId, int $warehouseId): bool
    {
        return ProductLot::query()
            ->whereKey($productLotId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->exists();
    }

    private function allowedBranchId(): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: app(CompanyScopeResolver::class)->resolve(request()),
        );
    }

    private function scopeMismatch(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'wms.putaway_rule_scope_mismatch', 'wms.putaway_rule_scope_mismatch');
    }

    /**
     * @return list<string>
     */
    private function relations(): array
    {
        return ['warehouse', 'productCategory', 'product', 'targetZone'];
    }
}

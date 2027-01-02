<?php

namespace App\Http\Controllers;

use App\Actions\SalesPromotions\RedeemSalesPromotionAction;
use App\Actions\SalesPromotions\SaveSalesPromotionAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\AssertsBranchReferenceScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\SalesPromotions\EvaluateSalesPromotionRequest;
use App\Http\Requests\SalesPromotions\IndexSalesPromotionRequest;
use App\Http\Requests\SalesPromotions\RedeemSalesPromotionRequest;
use App\Http\Requests\SalesPromotions\StoreSalesPromotionCouponRequest;
use App\Http\Requests\SalesPromotions\StoreSalesPromotionRequest;
use App\Http\Requests\SalesPromotions\UpdateSalesPromotionCouponRequest;
use App\Http\Requests\SalesPromotions\UpdateSalesPromotionRequest;
use App\Http\Resources\SalesPromotions\SalesPromotionCouponResource;
use App\Http\Resources\SalesPromotions\SalesPromotionRedemptionResource;
use App\Http\Resources\SalesPromotions\SalesPromotionResource;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionCoupon;
use App\Models\SalesPromotionRedemption;
use App\Models\SalesPromotionTarget;
use App\Services\Sales\SalesPromotionCalculator;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deterministic Sales Promotions & Coupon Engine (#2302).
 *
 * URL publik memakai `ulid` (Rule 10). Record lintas perusahaan ditolak 403 oleh
 * middleware `ResolvesCompanyScope` sebelum validasi; FK payload lintas perusahaan
 * juga ditolak 403 sebelum validasi (anti-oracle). Record cabang lain ditolak 404.
 */
class SalesPromotionController extends Controller
{
    use AssertsBranchReferenceScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as private companyScopeGetMiddleware;
    }

    public function index(IndexSalesPromotionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $perPage = min(max((int) ($validated['per_page'] ?? 15), 1), 100);

        $query = SalesPromotion::query()
            ->with(['branch'])
            ->withCount(['targets', 'coupons', 'redemptions'])
            ->tap(static fn ($builder) => CompanyQueryScope::apply($builder, $companyId))
            ->when(
                $branchId !== null,
                static fn ($builder) => $builder->where(static function ($inner) use ($branchId): void {
                    $inner->whereNull('branch_id')->orWhere('branch_id', $branchId);
                }),
            )
            ->when(
                is_string($validated['discount_type'] ?? null) && $validated['discount_type'] !== '',
                static fn ($builder) => $builder->where('discount_type', $validated['discount_type']),
            )
            ->when(
                is_string($validated['applies_to'] ?? null) && $validated['applies_to'] !== '',
                static fn ($builder) => $builder->where('applies_to', $validated['applies_to']),
            );

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $search = $validated['search'] ?? null;

        if (is_string($search) && trim($search) !== '') {
            $term = '%' . addcslashes(trim($search), '%_\\') . '%';
            $query->where(static fn ($inner) => $inner
                ->where('code', 'like', $term)
                ->orWhere('name', 'like', $term)
                ->orWhere('description', 'like', $term));
        }

        $activeOn = $validated['active_on'] ?? null;

        if (is_string($activeOn) && $activeOn !== '') {
            $day = Carbon::parse($activeOn);
            $start = $day->copy()->startOfDay();
            $end = $day->copy()->endOfDay();

            $query
                ->where(static fn ($inner) => $inner
                    ->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', $end))
                ->where(static fn ($inner) => $inner
                    ->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', $start));
        }

        $promotions = $query->orderByDesc('id')->paginate($perPage);

        return SalesPromotionResource::collection($promotions)->response();
    }

    public function store(StoreSalesPromotionRequest $request, SaveSalesPromotionAction $action): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->enforceBranchOnStore($validated);

        $targets = array_key_exists('targets', $validated) && is_array($validated['targets'])
            ? $validated['targets']
            : [];
        unset($validated['targets']);

        $validated = $this->normalizeWindow($validated);
        $validated['discount_value'] = $this->decimal4($validated['discount_value'] ?? null) ?? '0.0000';
        $validated['max_discount_amount'] = $this->decimal4($validated['max_discount_amount'] ?? null);
        $validated['min_subtotal'] = $this->decimal4($validated['min_subtotal'] ?? null) ?? '0.0000';
        $validated['used_count'] = 0;
        $validated['created_by'] = $request->user()?->id;
        $validated['updated_by'] = $request->user()?->id;

        $promotion = $action->create($validated, $targets);

        return (new SalesPromotionResource($promotion))->response()->setStatusCode(201);
    }

    public function show(SalesPromotion $salesPromotion): JsonResponse
    {
        $this->ensurePromotionInBranchScope($salesPromotion);

        $salesPromotion->load(['branch', 'targets', 'coupons', 'creator', 'updater']);
        $salesPromotion->loadCount(['redemptions']);

        return (new SalesPromotionResource($salesPromotion))->response();
    }

    public function update(
        UpdateSalesPromotionRequest $request,
        SalesPromotion $salesPromotion,
        SaveSalesPromotionAction $action,
    ): JsonResponse {
        $this->ensurePromotionInBranchScope($salesPromotion);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        $targets = array_key_exists('targets', $validated) && is_array($validated['targets'])
            ? $validated['targets']
            : null;
        unset($validated['targets']);

        $validated = $this->normalizeWindow($validated);

        if (array_key_exists('discount_value', $validated)) {
            $validated['discount_value'] = $this->decimal4($validated['discount_value'] ?? null) ?? '0.0000';
        }

        if (array_key_exists('max_discount_amount', $validated)) {
            $validated['max_discount_amount'] = $this->decimal4($validated['max_discount_amount'] ?? null);
        }

        if (array_key_exists('min_subtotal', $validated)) {
            $validated['min_subtotal'] = $this->decimal4($validated['min_subtotal'] ?? null) ?? '0.0000';
        }

        $validated['updated_by'] = $request->user()?->id;

        $promotion = $action->update($salesPromotion, $validated, $targets);

        return (new SalesPromotionResource($promotion))->response();
    }

    public function destroy(SalesPromotion $salesPromotion): JsonResponse
    {
        $this->ensurePromotionInBranchScope($salesPromotion);

        return $this->destroyModel($salesPromotion);
    }

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->companyScopeGetMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->ensurePromotionPayloadScopes($request);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    public function coupons(SalesPromotion $salesPromotion): JsonResponse
    {
        $this->ensurePromotionInBranchScope($salesPromotion);

        $coupons = SalesPromotionCoupon::query()
            ->where('sales_promotion_id', $salesPromotion->id)
            ->orderBy('id')
            ->get();

        return SalesPromotionCouponResource::collection($coupons)->response();
    }

    public function storeCoupon(
        StoreSalesPromotionCouponRequest $request,
        SalesPromotion $salesPromotion,
    ): JsonResponse {
        $this->ensurePromotionInBranchScope($salesPromotion);

        $validated = $request->validated();

        $coupon = SalesPromotionCoupon::query()->create([
            'company_id' => $this->activeCompanyId($request),
            'sales_promotion_id' => $salesPromotion->id,
            'code' => trim((string) $validated['code']),
            'max_uses' => $validated['max_uses'] ?? null,
            'used_count' => 0,
            'expires_at' => $this->normalizeDateValue($validated['expires_at'] ?? null, endOfDay: true),
            'is_active' => array_key_exists('is_active', $validated)
                ? (bool) $validated['is_active']
                : true,
        ]);

        return (new SalesPromotionCouponResource($coupon))->response()->setStatusCode(201);
    }

    public function updateCoupon(
        UpdateSalesPromotionCouponRequest $request,
        SalesPromotion $salesPromotion,
        SalesPromotionCoupon $coupon,
    ): JsonResponse {
        $this->ensurePromotionInBranchScope($salesPromotion);
        $this->ensureCouponBelongsToPromotion($coupon, $salesPromotion);

        $validated = $request->validated();

        if (array_key_exists('max_uses', $validated)) {
            $coupon->max_uses = $validated['max_uses'];
        }

        if (array_key_exists('expires_at', $validated)) {
            $coupon->expires_at = $this->normalizeDateValue($validated['expires_at'], endOfDay: true);
        }

        if (array_key_exists('is_active', $validated)) {
            $coupon->is_active = (bool) $validated['is_active'];
        }

        $coupon->save();

        return (new SalesPromotionCouponResource($coupon->refresh()))->response();
    }

    public function evaluate(
        EvaluateSalesPromotionRequest $request,
        SalesPromotionCalculator $calculator,
    ): JsonResponse {
        $validated = $request->validated();

        $result = $calculator->evaluate([
            'company_id' => $this->activeCompanyId($request),
            'branch_id' => $this->resolveBranchFromRequest($request),
            'customer_id' => $validated['customer_id'] ?? null,
            'coupon_code' => $validated['coupon_code'] ?? null,
            'items' => is_array($validated['items'] ?? null) ? $validated['items'] : [],
            'subtotal' => $validated['subtotal'] ?? null,
            'evaluated_at' => $validated['evaluated_at'] ?? null,
        ]);

        return response()->json(['data' => $result]);
    }

    public function redeem(
        RedeemSalesPromotionRequest $request,
        SalesPromotion $salesPromotion,
        RedeemSalesPromotionAction $action,
    ): JsonResponse {
        $this->ensurePromotionInBranchScope($salesPromotion);

        $redemption = $action->execute(
            $salesPromotion,
            $this->activeCompanyId($request),
            $request->validated(),
            $request->user()?->id,
        );

        $redemption->load(['salesPromotion', 'coupon', 'customer', 'redeemer']);

        return (new SalesPromotionRedemptionResource($redemption))->response()->setStatusCode(201);
    }

    public function redemptions(Request $request, SalesPromotion $salesPromotion): JsonResponse
    {
        $this->ensurePromotionInBranchScope($salesPromotion);

        // Promosi global tidak punya cabang; riwayat redemption bisa memuat pelanggan cabang lain.
        if ($salesPromotion->branch_id === null && $this->resolveBranchScope(null) !== null) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        $redemptions = SalesPromotionRedemption::query()
            ->where('company_id', $salesPromotion->company_id)
            ->where('sales_promotion_id', $salesPromotion->id)
            ->with(['salesPromotion', 'coupon', 'customer', 'redeemer'])
            ->orderByDesc('redeemed_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return SalesPromotionRedemptionResource::collection($redemptions)->response();
    }

    /**
     * @return array<string, class-string<Model>>
     */
    protected function payloadReferences(): array
    {
        return [
            'customer_id' => Customer::class,
            'product_id' => Product::class,
            'items.*.product_id' => Product::class,
        ];
    }

    /**
     * Rujukan payload yang tidak bisa dipetakan langsung ke satu model (target campuran
     * produk/kategori) dan kategori global yang hanya dipakai produk perusahaan lain.
     */
    private function ensurePromotionPayloadScopes(Request $request): void
    {
        $companyId = $this->activeCompanyId($request);
        $payload = $request->all();

        $productIds = [];
        $categoryIds = [];

        $productId = $this->positiveInt($payload['product_id'] ?? null);

        if ($productId !== null) {
            $productIds[$productId] = $productId;
        }

        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $itemProductId = $this->positiveInt($item['product_id'] ?? null);

            if ($itemProductId !== null) {
                $productIds[$itemProductId] = $itemProductId;
            }

            $itemCategoryId = $this->positiveInt($item['product_category_id'] ?? null);

            if ($itemCategoryId !== null) {
                $categoryIds[$itemCategoryId] = $itemCategoryId;
            }
        }

        $topCategoryId = $this->positiveInt($payload['product_category_id'] ?? null);

        if ($topCategoryId !== null) {
            $categoryIds[$topCategoryId] = $topCategoryId;
        }

        $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];

        foreach ($targets as $target) {
            if (! is_array($target)) {
                continue;
            }

            $targetId = $this->positiveInt($target['target_id'] ?? null);

            if ($targetId === null) {
                continue;
            }

            if (($target['target_type'] ?? null) === SalesPromotionTarget::TYPE_PRODUCT) {
                $productIds[$targetId] = $targetId;
            } elseif (($target['target_type'] ?? null) === SalesPromotionTarget::TYPE_CATEGORY) {
                $categoryIds[$targetId] = $targetId;
            }
        }

        $productsById = [];

        if ($productIds !== []) {
            $productsById = Product::query()
                ->whereIn('id', array_values($productIds))
                ->get(['id', 'branch_id'])
                ->keyBy('id')
                ->all();

            if ($productsById !== []) {
                $visibleProductIds = Product::query()
                    ->visibleToCompany($companyId)
                    ->whereIn('id', array_keys($productsById))
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                if (array_diff(array_keys($productsById), $visibleProductIds) !== []) {
                    throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
                }
            }
        }

        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId !== null) {
            $this->assertReferenceInBranchScope($payload['customer_id'] ?? null, Customer::class, $scopedBranchId);

            foreach ($productsById as $product) {
                if ($product->branch_id !== null && (int) $product->branch_id !== $scopedBranchId) {
                    throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
                }
            }
        }

        if ($categoryIds !== []) {
            $existingCategoryIds = ProductCategory::query()
                ->whereIn('id', array_values($categoryIds))
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            if ($existingCategoryIds !== []) {
                $visibleCategoryIds = Product::query()
                    ->visibleToCompany($companyId)
                    ->whereIn('product_category_id', $existingCategoryIds)
                    ->distinct()
                    ->pluck('product_category_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
                $anyCategoryIds = Product::query()
                    ->whereIn('product_category_id', $existingCategoryIds)
                    ->distinct()
                    ->pluck('product_category_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                if (array_diff($anyCategoryIds, $visibleCategoryIds) !== []) {
                    throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
                }
            }
        }
    }

    private function ensurePromotionInBranchScope(SalesPromotion $promotion): void
    {
        $scopedBranchId = $this->resolveBranchScope(null);

        if (
            $scopedBranchId !== null
            && $promotion->branch_id !== null
            && (int) $promotion->branch_id !== $scopedBranchId
        ) {
            abort(404);
        }
    }

    private function ensureCouponBelongsToPromotion(SalesPromotionCoupon $coupon, SalesPromotion $promotion): void
    {
        if ((int) $coupon->sales_promotion_id !== (int) $promotion->id) {
            abort(404);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function normalizeWindow(array $validated): array
    {
        if (array_key_exists('starts_at', $validated)) {
            $validated['starts_at'] = $this->normalizeDateValue($validated['starts_at'], endOfDay: false);
        }

        if (array_key_exists('ends_at', $validated)) {
            $validated['ends_at'] = $this->normalizeDateValue($validated['ends_at'], endOfDay: true);
        }

        return $validated;
    }

    private function normalizeDateValue(mixed $value, bool $endOfDay): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $text = (string) $value;
        $date = Carbon::parse($text);

        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $text) === 1) {
            return $endOfDay ? $date->endOfDay() : $date->startOfDay();
        }

        return $date;
    }

    private function decimal4(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = BcMath::normalizeDecimalString($value);

        if ($normalized === null) {
            return null;
        }

        $rounded = BcMath::round($normalized, 4);

        return bccomp($rounded, '0', 4) < 0 ? '0.0000' : $rounded;
    }

    private function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }
}

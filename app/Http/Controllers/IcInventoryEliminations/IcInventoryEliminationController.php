<?php

namespace App\Http\Controllers\IcInventoryEliminations;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\IntercompanyInventoryLotLedger;
use App\Models\Product;
use App\Services\Consolidation\ConsolidationGroupResolver;
use App\Services\IcInventoryEliminations\IcInventoryProfitEliminator;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * API buku lot persediaan antar perusahaan & pratinjau eliminasi laba belum terealisasi (T9A-PR4, #1681).
 *
 * Seluruh query/aksi dibatasi perusahaan aktif (`parent_company_id`). URL publik memakai ULID.
 * Record perusahaan lain -> 403 `company.scope_forbidden`; record terkunci run konsolidasi -> 422
 * `ic_inventory.locked_by_consolidation`; penjual = pembeli -> 422 `ic_inventory.same_company_forbidden`.
 */
class IcInventoryEliminationController extends Controller
{
    use ResolvesCompanyScope;

    private const RELATIONS = [
        'parentCompany',
        'sellerCompany',
        'buyerCompany',
        'product',
        'lockedConsolidationRun',
        'creator',
    ];

    private const DECIMAL_15_4_REGEX = 'regex:/\A\d{1,11}(\.\d{1,4})?\z/';

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $query = IntercompanyInventoryLotLedger::query()
            ->with(self::RELATIONS)
            ->where('parent_company_id', $companyId);

        foreach (['seller_company_id', 'buyer_company_id', 'product_id'] as $filter) {
            $value = $this->plainId($request->input($filter));

            if ($value !== null) {
                $query->where($filter, $value);
            }
        }

        if ($request->filled('only_open') && $request->boolean('only_open')) {
            $query->where('quantity_on_hand', '>', 0);
        }

        $lots = $query
            ->orderByDesc('transfer_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => $lots->getCollection()
                ->map(fn (IntercompanyInventoryLotLedger $lot): array => $this->payload($lot))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $lots->currentPage(),
                'from' => $lots->firstItem(),
                'last_page' => $lots->lastPage(),
                'per_page' => $lots->perPage(),
                'to' => $lots->lastItem(),
                'total' => $lots->total(),
            ],
            'links' => [
                'first' => $lots->url(1),
                'last' => $lots->url($lots->lastPage()),
                'prev' => $lots->previousPageUrl(),
                'next' => $lots->nextPageUrl(),
            ],
        ]);
    }

    public function show(Request $request, IntercompanyInventoryLotLedger $icInventoryLotLedger): JsonResponse
    {
        $this->abortUnlessCompanyInScope($request, (int) $icInventoryLotLedger->parent_company_id);

        return $this->present($icInventoryLotLedger);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rulesFor($request));
        $companyId = $this->activeCompanyId($request);
        $sellerId = (int) $validated['seller_company_id'];
        $buyerId = (int) $validated['buyer_company_id'];
        $productId = (int) $validated['product_id'];

        if ($sellerId === $buyerId) {
            throw $this->sameCompanyError();
        }

        $this->assertProductInScope($productId, $sellerId, $buyerId, $companyId);
        $this->assertQuantityOnHandWithinTransferred(
            (string) $validated['quantity_on_hand'],
            (string) $validated['quantity_transferred'],
        );
        $this->assertUniqueLot($validated, null, null, $companyId);

        try {
            $lot = IntercompanyInventoryLotLedger::query()->create([
                ...$validated,
                'parent_company_id' => $companyId,
                'created_by' => Auth::id(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateLotError();
        }

        return $this->present($lot->refresh(), 201);
    }

    public function update(Request $request, IntercompanyInventoryLotLedger $icInventoryLotLedger): JsonResponse
    {
        $this->abortUnlessCompanyInScope($request, (int) $icInventoryLotLedger->parent_company_id);
        $this->abortIfLocked($icInventoryLotLedger);

        $validated = $request->validate($this->rulesFor($request, $icInventoryLotLedger));
        $companyId = $this->activeCompanyId($request);
        $sellerId = isset($validated['seller_company_id'])
            ? (int) $validated['seller_company_id']
            : (int) $icInventoryLotLedger->seller_company_id;
        $buyerId = isset($validated['buyer_company_id'])
            ? (int) $validated['buyer_company_id']
            : (int) $icInventoryLotLedger->buyer_company_id;
        $productId = isset($validated['product_id'])
            ? (int) $validated['product_id']
            : (int) $icInventoryLotLedger->product_id;

        if ($sellerId === $buyerId) {
            throw $this->sameCompanyError();
        }

        $this->assertProductInScope($productId, $sellerId, $buyerId, $companyId);
        $this->assertQuantityOnHandWithinTransferred(
            isset($validated['quantity_on_hand'])
                ? (string) $validated['quantity_on_hand']
                : (string) $icInventoryLotLedger->quantity_on_hand,
            isset($validated['quantity_transferred'])
                ? (string) $validated['quantity_transferred']
                : (string) $icInventoryLotLedger->quantity_transferred,
        );
        $this->assertUniqueLot($validated, (int) $icInventoryLotLedger->id, $icInventoryLotLedger, $companyId);

        try {
            $icInventoryLotLedger->update($validated);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateLotError();
        }

        return $this->present($icInventoryLotLedger->refresh());
    }

    public function destroy(Request $request, IntercompanyInventoryLotLedger $icInventoryLotLedger): JsonResponse
    {
        $this->abortUnlessCompanyInScope($request, (int) $icInventoryLotLedger->parent_company_id);
        $this->abortIfLocked($icInventoryLotLedger);

        return $this->destroyModel($icInventoryLotLedger);
    }

    public function preview(Request $request, IcInventoryProfitEliminator $eliminator): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['bail', 'required', $this->plainIdRule(), 'integer', 'exists:fiscal_years,id'],
            'as_of_date' => ['bail', 'required', 'date_format:Y-m-d'],
        ]);

        $fiscalYear = FiscalYear::query()->findOrFail((int) $validated['fiscal_year_id']);

        return response()->json([
            'data' => $eliminator->evaluate(
                $this->activeCompanyId($request),
                $fiscalYear,
                (string) $validated['as_of_date'],
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rulesFor(Request $request, ?IntercompanyInventoryLotLedger $lot = null): array
    {
        $presence = $lot === null ? ['required'] : ['sometimes', 'required'];
        $decimalRules = ['bail', ...$presence, 'numeric', 'decimal:0,4', self::DECIMAL_15_4_REGEX];
        $companyRule = $this->companyInGroupRule($this->activeCompanyId($request));

        return [
            'seller_company_id' => ['bail', ...$presence, $this->plainIdRule(), $companyRule],
            'buyer_company_id' => ['bail', ...$presence, $this->plainIdRule(), $companyRule],
            'product_id' => ['bail', ...$presence, $this->plainIdRule(), 'integer', 'exists:products,id'],
            'lot_code' => ['bail', ...$presence, 'string', 'max:80'],
            'transfer_reference' => ['bail', ...$presence, 'string', 'max:80'],
            'transfer_date' => ['bail', ...$presence, 'date_format:Y-m-d'],
            'quantity_transferred' => [...$decimalRules, 'gt:0'],
            'quantity_on_hand' => [...$decimalRules, 'gte:0'],
            'seller_unit_cost_functional' => [...$decimalRules, 'gte:0'],
            'buyer_unit_cost_functional' => [...$decimalRules, 'gte:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return list<int>
     */
    private function groupCompanyIds(int $companyId): array
    {
        $rootId = $companyId;
        $visited = [];

        while (! isset($visited[$rootId])) {
            $visited[$rootId] = true;
            $parentId = Company::query()->whereKey($rootId)->value('parent_company_id');

            if ($parentId === null) {
                break;
            }

            $rootId = (int) $parentId;
        }

        $ids = [$companyId => true];
        $root = Company::query()->find($rootId);

        if ($root !== null) {
            foreach (app(ConsolidationGroupResolver::class)->resolve($root) as $entry) {
                $ids[(int) $entry['company']->id] = true;
            }
        }

        return array_map(intval(...), array_keys($ids));
    }

    private function companyInGroupRule(int $companyId): Closure
    {
        $allowed = $this->groupCompanyIds($companyId);

        return function (string $attribute, mixed $value, Closure $fail) use ($allowed): void {
            $id = $this->plainId($value);

            if ($id === null || ! in_array($id, $allowed, true)) {
                $fail(__('company.invalid_id', ['attribute' => $attribute]));
            }
        };
    }

    private function assertProductInScope(int $productId, int $sellerId, int $buyerId, int $companyId): void
    {
        $product = Product::query()->find($productId);

        if ($product === null) {
            throw ValidationException::withMessages([
                'product_id' => [__('company.invalid_id', ['attribute' => 'product_id'])],
            ]);
        }

        $productCompanyId = $product->getAttribute('company_id');
        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();
        $allowedCompanyIds = [$sellerId, $buyerId, $companyId];

        if ($defaultCompanyId !== null) {
            $allowedCompanyIds[] = $defaultCompanyId;
        }

        if ($productCompanyId !== null && ! in_array((int) $productCompanyId, $allowedCompanyIds, true)) {
            throw ValidationException::withMessages([
                'product_id' => [__('company.invalid_id', ['attribute' => 'product_id'])],
            ]);
        }
    }

    private function assertQuantityOnHandWithinTransferred(string $quantityOnHand, string $quantityTransferred): void
    {
        if (bccomp($quantityOnHand, $quantityTransferred, 4) > 0) {
            throw ValidationException::withMessages([
                'quantity_on_hand' => [__('stock_transfer.qty_received_exceeds')],
            ]);
        }
    }

    private function plainIdRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($this->plainId($value) === null) {
                $fail(__('company.invalid_id', ['attribute' => $attribute]));
            }
        };
    }

    private function plainId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertUniqueLot(
        array $validated,
        ?int $ignoreId,
        ?IntercompanyInventoryLotLedger $current,
        int $companyId,
    ): void {
        $buyerId = isset($validated['buyer_company_id']) ? (int) $validated['buyer_company_id'] : $current?->buyer_company_id;
        $productId = isset($validated['product_id']) ? (int) $validated['product_id'] : $current?->product_id;
        $lotCode = $validated['lot_code'] ?? $current?->lot_code;

        if ($buyerId === null || $productId === null || $lotCode === null) {
            return;
        }

        $exists = IntercompanyInventoryLotLedger::query()
            ->where('parent_company_id', $companyId)
            ->where('buyer_company_id', $buyerId)
            ->where('product_id', $productId)
            ->where('lot_code', $lotCode)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw $this->duplicateLotError();
        }
    }

    private function duplicateLotError(): ValidationException
    {
        return ValidationException::withMessages([
            'lot_code' => [__('ic_inventory.duplicate_lot')],
        ]);
    }

    private function abortIfLocked(IntercompanyInventoryLotLedger $lot): void
    {
        if ($lot->locked_consolidation_run_id !== null) {
            throw ApiErrorException::translated(422, 'ic_inventory.locked_by_consolidation', 'ic_inventory.locked_by_consolidation');
        }
    }

    private function sameCompanyError(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'ic_inventory.same_company_forbidden', 'ic_inventory.same_company_forbidden');
    }

    private function present(IntercompanyInventoryLotLedger $lot, int $status = 200): JsonResponse
    {
        $lot->load(self::RELATIONS);

        return response()->json(['data' => $this->payload($lot)], $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(IntercompanyInventoryLotLedger $lot): array
    {
        return [
            'id' => (int) $lot->id,
            'ulid' => $lot->ulid,
            'parent_company_id' => (int) $lot->parent_company_id,
            'seller_company_id' => (int) $lot->seller_company_id,
            'buyer_company_id' => (int) $lot->buyer_company_id,
            'product_id' => (int) $lot->product_id,
            'lot_code' => $lot->lot_code,
            'transfer_reference' => $lot->transfer_reference,
            'transfer_date' => $lot->transfer_date->toDateString(),
            'quantity_transferred' => (string) $lot->quantity_transferred,
            'quantity_on_hand' => (string) $lot->quantity_on_hand,
            'seller_unit_cost_functional' => (string) $lot->seller_unit_cost_functional,
            'buyer_unit_cost_functional' => (string) $lot->buyer_unit_cost_functional,
            'notes' => $lot->notes,
            'locked_consolidation_run_id' => $lot->locked_consolidation_run_id !== null ? (int) $lot->locked_consolidation_run_id : null,
            'created_by' => $lot->created_by !== null ? (int) $lot->created_by : null,
            'parent_company' => $lot->parentCompany?->only(['id', 'ulid', 'code', 'name']),
            'seller_company' => $lot->sellerCompany?->only(['id', 'ulid', 'code', 'name']),
            'buyer_company' => $lot->buyerCompany?->only(['id', 'ulid', 'code', 'name']),
            'product' => $lot->product?->only(['id', 'ulid', 'code', 'name']),
            'locked_consolidation_run' => $lot->lockedConsolidationRun?->only(['id', 'ulid', 'run_number', 'status']),
            'creator' => $lot->creator?->only(['id', 'name']),
            'created_at' => $lot->created_at?->toIso8601String(),
            'updated_at' => $lot->updated_at?->toIso8601String(),
        ];
    }
}

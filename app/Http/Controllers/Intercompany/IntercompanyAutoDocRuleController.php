<?php

namespace App\Http\Controllers\Intercompany;

use App\Actions\Intercompany\MirrorCustomerInvoiceToSupplierBillAction;
use App\Actions\Intercompany\MirrorPurchaseOrderToSalesOrderAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Intercompany\MirrorIntercompanyCustomerInvoiceRequest;
use App\Http\Requests\Intercompany\MirrorIntercompanyPurchaseOrderRequest;
use App\Http\Requests\Intercompany\SaveIntercompanyAutoDocRuleRequest;
use App\Http\Resources\Intercompany\IntercompanyAutoDocRuleResource;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\IntercompanyAutoDocLink;
use App\Models\IntercompanyAutoDocRule;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Aturan pairing dokumen otomatis antar perusahaan (#2310). Route key `ulid` (Rule 10).
 *
 * Keamanan:
 * - Pengguna tanpa `view_all_companies` hanya melihat aturan yang melibatkan perusahaan aktifnya;
 *   aturan pasangan perusahaan lain berstatus 404.
 * - Tulis/mirror mewajibkan akses ke KEDUA perusahaan (buyer & seller) -> 403 `company.scope_forbidden`.
 * - Rujukan cabang/gudang/pemasok/pelanggan milik perusahaan asing (atau tidak cocok dengan sisi
 *   perusahaan aturan) ditolak 403 SEBELUM validasi (anti-oracle 422 `exists`).
 */
class IntercompanyAutoDocRuleController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $scopeCompanyId = $this->scopeCompanyId($request);
        $scopedBranchId = $this->resolveBranchScope(null);
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = $this->stringFilter($request, 'search');

        $rules = IntercompanyAutoDocRule::query()
            ->with(IntercompanyAutoDocRule::RESOURCE_RELATIONS)
            ->when($scopeCompanyId !== null, fn (Builder $query) => $query->where(function (Builder $inner) use ($scopeCompanyId): void {
                $inner->where('buyer_company_id', $scopeCompanyId)->orWhere('seller_company_id', $scopeCompanyId);
            }))
            ->when($scopedBranchId !== null, fn (Builder $query) => $query->where(function (Builder $inner) use ($scopedBranchId): void {
                $inner->where('buyer_branch_id', $scopedBranchId)->orWhere('seller_branch_id', $scopedBranchId);
            }))
            ->when($search !== null, function (Builder $query) use ($search): void {
                $term = '%' . addcslashes($search, '%_\\') . '%';
                $query->where(function (Builder $inner) use ($term): void {
                    $inner->where('notes', 'like', $term)
                        ->orWhereHas('buyerCompany', fn (Builder $company) => $company->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('sellerCompany', fn (Builder $company) => $company->where('name', 'like', $term)->orWhere('code', 'like', $term));
                });
            })
            ->orderByDesc('id')
            ->paginate($perPage);

        return IntercompanyAutoDocRuleResource::collection($rules)->response();
    }

    public function show(Request $request, IntercompanyAutoDocRule $intercompanyAutoDocRule): JsonResponse
    {
        $this->ensureVisible($request, $intercompanyAutoDocRule);
        $this->ensureRuleInBranchScope($intercompanyAutoDocRule);

        return $this->present($intercompanyAutoDocRule);
    }

    public function store(Request $request): JsonResponse
    {
        // Cakupan perusahaan & rujukan diperiksa pada input mentah SEBELUM validasi (anti-oracle).
        $this->ensurePayloadAllowed($request, null);

        $validated = $request->validate(SaveIntercompanyAutoDocRuleRequest::rulesFor(true));
        $this->assertDomain($validated, null);

        $rule = $this->persist(fn (): IntercompanyAutoDocRule => IntercompanyAutoDocRule::query()->create([
            ...$validated,
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
        ]));

        return $this->present($rule, 201);
    }

    public function update(Request $request, IntercompanyAutoDocRule $intercompanyAutoDocRule): JsonResponse
    {
        $this->ensureVisible($request, $intercompanyAutoDocRule);
        $this->ensureRuleInBranchScope($intercompanyAutoDocRule);
        $this->ensurePayloadAllowed($request, $intercompanyAutoDocRule);

        $validated = $request->validate(SaveIntercompanyAutoDocRuleRequest::rulesFor(false));
        $this->assertDomain([...$this->companyPair($intercompanyAutoDocRule), ...$validated], $intercompanyAutoDocRule->id);

        $rule = $this->persist(function () use ($intercompanyAutoDocRule, $validated): IntercompanyAutoDocRule {
            $intercompanyAutoDocRule->update([...$validated, 'updated_by' => Auth::id()]);

            return $intercompanyAutoDocRule;
        });

        return $this->present($rule);
    }

    public function destroy(Request $request, IntercompanyAutoDocRule $intercompanyAutoDocRule): JsonResponse
    {
        $this->ensureVisible($request, $intercompanyAutoDocRule);
        $this->ensureRuleInBranchScope($intercompanyAutoDocRule);
        $this->ensureCanAccessRuleCompanies($request, $intercompanyAutoDocRule);

        DB::transaction(function () use ($intercompanyAutoDocRule): void {
            /** @var IntercompanyAutoDocRule $locked */
            $locked = IntercompanyAutoDocRule::query()->lockForUpdate()->findOrFail($intercompanyAutoDocRule->id);

            if (IntercompanyAutoDocLink::query()->where('rule_id', $locked->id)->exists()) {
                throw ApiErrorException::translated(409, 'intercompany_auto_doc.rule_in_use', 'intercompany_auto_doc.rule_in_use');
            }

            $locked->delete();
        });

        return response()->json(null, 204);
    }

    public function mirrorPurchaseOrder(
        MirrorIntercompanyPurchaseOrderRequest $request,
        IntercompanyAutoDocRule $intercompanyAutoDocRule,
        MirrorPurchaseOrderToSalesOrderAction $action,
    ): JsonResponse {
        $this->ensureCanAccessRuleCompanies($request, $intercompanyAutoDocRule);
        $this->ensureRuleInBranchScope($intercompanyAutoDocRule);
        $this->assertAutoGenerateEnabled($intercompanyAutoDocRule, 'so');

        $purchaseOrder = $this->findPurchaseOrderByUlid((string) $request->validated('purchase_order_ulid'));

        if ((int) $purchaseOrder->company_id !== (int) $intercompanyAutoDocRule->buyer_company_id) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $warehouseBranchId = $purchaseOrder->warehouse()->value('branch_id');
        $this->ensureSourceBranchInScope($warehouseBranchId !== null ? (int) $warehouseBranchId : null);

        if ((int) $purchaseOrder->supplier_id !== (int) $intercompanyAutoDocRule->buyer_supplier_id) {
            throw ApiErrorException::translated(422, 'intercompany_auto_doc.source_mismatch', 'intercompany_auto_doc.source_mismatch');
        }

        return response()->json([
            'data' => $action->execute($intercompanyAutoDocRule, $purchaseOrder, $request->user()?->id),
        ], 201);
    }

    public function mirrorCustomerInvoice(
        MirrorIntercompanyCustomerInvoiceRequest $request,
        IntercompanyAutoDocRule $intercompanyAutoDocRule,
        MirrorCustomerInvoiceToSupplierBillAction $action,
    ): JsonResponse {
        $this->ensureCanAccessRuleCompanies($request, $intercompanyAutoDocRule);
        $this->ensureRuleInBranchScope($intercompanyAutoDocRule);
        $this->assertAutoGenerateEnabled($intercompanyAutoDocRule, 'bill');

        $customerInvoice = $this->findCustomerInvoiceByUlid((string) $request->validated('customer_invoice_ulid'));

        if ((int) $customerInvoice->company_id !== (int) $intercompanyAutoDocRule->seller_company_id) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $this->ensureSourceBranchInScope((int) $customerInvoice->branch_id);

        if ((int) $customerInvoice->customer_id !== (int) $intercompanyAutoDocRule->seller_customer_id) {
            throw ApiErrorException::translated(422, 'intercompany_auto_doc.source_mismatch', 'intercompany_auto_doc.source_mismatch');
        }

        return response()->json([
            'data' => $action->execute($intercompanyAutoDocRule, $customerInvoice, $request->user()?->id),
        ], 201);
    }

    /**
     * null = admin lintas perusahaan; selain itu perusahaan aktif request.
     */
    private function scopeCompanyId(Request $request): ?int
    {
        if (app(CompanyScopeResolver::class)->userCanViewAllCompanies($request->user())) {
            return null;
        }

        return $this->activeCompanyId($request);
    }

    private function ensureVisible(Request $request, IntercompanyAutoDocRule $rule): void
    {
        $scopeCompanyId = $this->scopeCompanyId($request);

        if ($scopeCompanyId === null) {
            return;
        }

        if ((int) $rule->buyer_company_id !== $scopeCompanyId && (int) $rule->seller_company_id !== $scopeCompanyId) {
            abort(404);
        }
    }

    private function ensureCanAccessRuleCompanies(Request $request, IntercompanyAutoDocRule $rule): void
    {
        $user = $request->user();

        foreach ([$rule->buyer_company_id, $rule->seller_company_id] as $companyId) {
            if (! $this->userCanAccessCompany($user, (int) $companyId)) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }
        }
    }

    private function ensureRuleInBranchScope(IntercompanyAutoDocRule $rule): void
    {
        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId === null) {
            return;
        }

        if ((int) $rule->buyer_branch_id !== $scopedBranchId && (int) $rule->seller_branch_id !== $scopedBranchId) {
            abort(404);
        }
    }

    private function ensureSourceBranchInScope(?int $sourceBranchId): void
    {
        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId === null) {
            return;
        }

        if ($sourceBranchId === null || $sourceBranchId !== $scopedBranchId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }

    private function assertAutoGenerateEnabled(IntercompanyAutoDocRule $rule, string $kind): void
    {
        if (! $rule->is_enabled) {
            throw ApiErrorException::translated(422, 'intercompany_auto_doc.rule_disabled', 'intercompany_auto_doc.rule_disabled');
        }

        if ($kind === 'so' && ! $rule->auto_generate_so_from_po) {
            throw ApiErrorException::translated(422, 'intercompany_auto_doc.auto_generate_so_disabled', 'intercompany_auto_doc.auto_generate_so_disabled');
        }

        if ($kind === 'bill' && ! $rule->auto_generate_bill_from_invoice) {
            throw ApiErrorException::translated(422, 'intercompany_auto_doc.auto_generate_bill_disabled', 'intercompany_auto_doc.auto_generate_bill_disabled');
        }
    }

    private function findPurchaseOrderByUlid(string $ulid): PurchaseOrder
    {
        $normalized = strtolower(trim($ulid));
        $purchaseOrder = Str::isUlid($normalized)
            ? PurchaseOrder::query()->where('ulid', $normalized)->first()
            : null;

        if ($purchaseOrder === null) {
            throw ValidationException::withMessages([
                'purchase_order_ulid' => [__('intercompany_auto_doc.purchase_order_not_found')],
            ]);
        }

        return $purchaseOrder;
    }

    private function findCustomerInvoiceByUlid(string $ulid): CustomerInvoice
    {
        $normalized = strtolower(trim($ulid));
        $invoice = Str::isUlid($normalized)
            ? CustomerInvoice::query()->where('ulid', $normalized)->first()
            : null;

        if ($invoice === null) {
            throw ValidationException::withMessages([
                'customer_invoice_ulid' => [__('intercompany_auto_doc.customer_invoice_not_found')],
            ]);
        }

        return $invoice;
    }

    /**
     * Pemeriksaan anti-oracle SEBELUM validasi: akses ke kedua perusahaan, self-pair, dan
     * kepemilikan rujukan (supplier/customer/branch/warehouse) terhadap sisi perusahaannya.
     */
    private function ensurePayloadAllowed(Request $request, ?IntercompanyAutoDocRule $current): void
    {
        $user = $request->user();
        $buyerCompanyId = $this->effectiveId($request, 'buyer_company_id', $current);
        $sellerCompanyId = $this->effectiveId($request, 'seller_company_id', $current);

        foreach ([$buyerCompanyId, $sellerCompanyId] as $companyId) {
            if ($companyId !== null && ! $this->userCanAccessCompany($user, $companyId)) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }
        }

        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId !== null) {
            foreach (['buyer_branch_id', 'seller_branch_id'] as $key) {
                $branchId = $this->effectiveId($request, $key, $current);

                if ($branchId !== null && $branchId !== $scopedBranchId) {
                    throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
                }
            }
        }

        if ($buyerCompanyId !== null && $sellerCompanyId !== null && $buyerCompanyId === $sellerCompanyId) {
            throw ApiErrorException::translated(422, 'intercompany_auto_doc.same_company', 'intercompany_auto_doc.same_company');
        }

        $this->assertReferenceBelongsToCompany(
            $this->effectiveId($request, 'buyer_branch_id', $current),
            $buyerCompanyId,
            Branch::class,
        );
        $this->assertReferenceBelongsToCompany(
            $this->effectiveId($request, 'seller_branch_id', $current),
            $sellerCompanyId,
            Branch::class,
        );
        $this->assertReferenceBelongsToCompany(
            $this->effectiveId($request, 'buyer_supplier_id', $current),
            $buyerCompanyId,
            Supplier::class,
        );
        $this->assertReferenceBelongsToCompany(
            $this->effectiveId($request, 'seller_customer_id', $current),
            $sellerCompanyId,
            Customer::class,
        );
        $this->assertReferenceBelongsToCompany(
            $this->effectiveId($request, 'buyer_warehouse_id', $current),
            $buyerCompanyId,
            Warehouse::class,
        );
        $this->assertReferenceBelongsToCompany(
            $this->effectiveId($request, 'seller_warehouse_id', $current),
            $sellerCompanyId,
            Warehouse::class,
        );
    }

    private function effectiveId(Request $request, string $key, ?IntercompanyAutoDocRule $current): ?int
    {
        if ($request->exists($key)) {
            return $this->coerceId($request->input($key));
        }

        $value = $current?->getAttribute($key);

        return $value === null ? null : (int) $value;
    }

    private function coerceId(mixed $value): ?int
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
     * @param  class-string<Branch|Supplier|Customer|Warehouse>  $modelClass
     */
    private function assertReferenceBelongsToCompany(?int $referenceId, ?int $companyId, string $modelClass): void
    {
        if ($referenceId === null || $companyId === null) {
            return;
        }

        $model = $modelClass::query()->find($referenceId);

        if ($model === null) {
            return;
        }

        if ($this->referenceCompanyId($model) !== $companyId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }

    private function referenceCompanyId(Branch|Supplier|Customer|Warehouse $model): int
    {
        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();
        $companyId = $model->getAttribute('company_id');

        if ($companyId !== null) {
            return (int) $companyId;
        }

        if ($model instanceof Warehouse) {
            $branchId = $model->getAttribute('branch_id');

            if ($branchId !== null) {
                $branchCompanyId = Branch::query()->whereKey($branchId)->value('company_id');

                if ($branchCompanyId !== null) {
                    return (int) $branchCompanyId;
                }
            }
        }

        return (int) $defaultCompanyId;
    }

    private function userCanAccessCompany(?User $user, int $companyId): bool
    {
        if ($user === null) {
            return false;
        }

        $resolver = app(CompanyScopeResolver::class);

        if ($resolver->userCanViewAllCompanies($user)) {
            return true;
        }

        return ($resolver->userCompanyId($user) ?? $resolver->defaultCompanyId()) === $companyId;
    }

    /**
     * @return array{buyer_company_id: int, seller_company_id: int}
     */
    private function companyPair(IntercompanyAutoDocRule $rule): array
    {
        return [
            'buyer_company_id' => (int) $rule->buyer_company_id,
            'seller_company_id' => (int) $rule->seller_company_id,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertDomain(array $attributes, ?int $ignoreId): void
    {
        if ((int) $attributes['buyer_company_id'] === (int) $attributes['seller_company_id']) {
            throw ApiErrorException::translated(422, 'intercompany_auto_doc.same_company', 'intercompany_auto_doc.same_company');
        }

        $exists = IntercompanyAutoDocRule::query()
            ->where('buyer_company_id', (int) $attributes['buyer_company_id'])
            ->where('seller_company_id', (int) $attributes['seller_company_id'])
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw $this->duplicatePair();
        }
    }

    /**
     * @param  callable(): IntercompanyAutoDocRule  $callback
     */
    private function persist(callable $callback): IntercompanyAutoDocRule
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicatePair();
        }
    }

    private function duplicatePair(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'intercompany_auto_doc.duplicate_pair', 'intercompany_auto_doc.duplicate_pair');
    }

    private function stringFilter(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function present(IntercompanyAutoDocRule $rule, int $status = 200): JsonResponse
    {
        $rule->load(IntercompanyAutoDocRule::RESOURCE_RELATIONS);

        return (new IntercompanyAutoDocRuleResource($rule))->response()->setStatusCode($status);
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\PurchaseRfqs\AwardPurchaseRfqAction;
use App\Actions\PurchaseRfqs\BuildPurchaseRfqComparisonAction;
use App\Actions\PurchaseRfqs\CancelPurchaseRfqAction;
use App\Actions\PurchaseRfqs\CreatePurchaseRfqAction;
use App\Actions\PurchaseRfqs\IndexPurchaseRfqsAction;
use App\Actions\PurchaseRfqs\RecordPurchaseRfqQuoteAction;
use App\Actions\PurchaseRfqs\SendPurchaseRfqAction;
use App\Actions\PurchaseRfqs\UpdatePurchaseRfqAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\PurchaseRfqs\AwardPurchaseRfqRequest;
use App\Http\Requests\PurchaseRfqs\CancelPurchaseRfqRequest;
use App\Http\Requests\PurchaseRfqs\IndexPurchaseRfqRequest;
use App\Http\Requests\PurchaseRfqs\RecordPurchaseRfqQuoteRequest;
use App\Http\Requests\PurchaseRfqs\StorePurchaseRfqRequest;
use App\Http\Requests\PurchaseRfqs\UpdatePurchaseRfqRequest;
use App\Http\Resources\PurchaseRfqs\PurchaseRfqCollection;
use App\Http\Resources\PurchaseRfqs\PurchaseRfqResource;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRfq;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Support\Database\TransactionRetrier;
use App\Support\Validation\StrictPositiveInt;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * REST API multi-supplier RFQ & perbandingan penawaran (#2300).
 *
 * Route key `ulid`. Perusahaan diperiksa {@see ResolvesCompanyScope} sebelum validasi; rujukan
 * cabang asing pada payload ditolak 403 `purchase_rfq.scope_forbidden` sebelum validasi (anti-oracle).
 */
class PurchaseRfqController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as protected companyScopeMiddleware;
    }

    public function index(IndexPurchaseRfqRequest $request, IndexPurchaseRfqsAction $action): JsonResponse
    {
        $purchaseRfqs = $action->execute(
            $request,
            $this->resolveBranchFromRequest($request),
            $this->activeCompanyId($request),
        );

        return (new PurchaseRfqCollection($purchaseRfqs))->response();
    }

    public function store(StorePurchaseRfqRequest $request, CreatePurchaseRfqAction $action): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);

        if (empty($validated['branch_id']) && ! empty($validated['purchase_request_id'])) {
            $branchId = PurchaseRequest::query()
                ->whereKey((int) $validated['purchase_request_id'])
                ->value('branch_id');

            if ($branchId !== null) {
                $validated['branch_id'] = (int) $branchId;
            }
        }

        $this->enforceBranchOnStore($validated);

        $items = $validated['items'] ?? null;
        $suppliers = $validated['suppliers'] ?? null;
        unset($validated['items'], $validated['suppliers']);

        $validated['created_by'] = Auth::id();
        $validated['updated_by'] = Auth::id();

        $purchaseRfq = $action->execute($validated, $items, $suppliers);

        return (new PurchaseRfqResource($purchaseRfq->load($this->detailRelations())))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, PurchaseRfq $purchaseRfq): JsonResponse
    {
        $this->ensureRfqInScope($request, $purchaseRfq);

        return (new PurchaseRfqResource($purchaseRfq->load($this->detailRelations())))->response();
    }

    public function update(
        UpdatePurchaseRfqRequest $request,
        PurchaseRfq $purchaseRfq,
        UpdatePurchaseRfqAction $action,
    ): JsonResponse {
        $this->ensureRfqInScope($request, $purchaseRfq);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        $items = array_key_exists('items', $validated) ? ($validated['items'] ?? []) : null;
        $suppliers = array_key_exists('suppliers', $validated) ? ($validated['suppliers'] ?? []) : null;
        unset($validated['items'], $validated['suppliers']);

        $validated['updated_by'] = Auth::id();

        $updated = $action->execute($purchaseRfq, $validated, $items, $suppliers);

        return (new PurchaseRfqResource($updated->load($this->detailRelations())))->response();
    }

    public function destroy(Request $request, PurchaseRfq $purchaseRfq): JsonResponse
    {
        $this->ensureRfqInScope($request, $purchaseRfq);

        return TransactionRetrier::run(function () use ($purchaseRfq): JsonResponse {
            /** @var PurchaseRfq $locked */
            $locked = PurchaseRfq::query()->whereKey($purchaseRfq->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PurchaseRfq::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'purchase_rfq.not_draft', 'purchase_rfq.not_draft');
            }

            $locked->delete();

            return response()->json(null, 204);
        });
    }

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->normalizeSupplierPayload($request);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
            ...$this->companyScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->ensurePayloadInBranchScope($request);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    public function send(Request $request, PurchaseRfq $purchaseRfq, SendPurchaseRfqAction $action): JsonResponse
    {
        $this->ensureRfqInScope($request, $purchaseRfq);

        $updated = $action->execute($purchaseRfq, Auth::id());

        return (new PurchaseRfqResource($updated->load($this->detailRelations())))->response();
    }

    public function recordQuote(
        RecordPurchaseRfqQuoteRequest $request,
        PurchaseRfq $purchaseRfq,
        RecordPurchaseRfqQuoteAction $action,
    ): JsonResponse {
        $this->ensureRfqInScope($request, $purchaseRfq);

        $updated = $action->execute($purchaseRfq, $request->validated(), Auth::id());

        return (new PurchaseRfqResource($updated->load($this->detailRelations())))->response();
    }

    public function comparison(
        Request $request,
        PurchaseRfq $purchaseRfq,
        BuildPurchaseRfqComparisonAction $action,
    ): JsonResponse {
        $this->ensureRfqInScope($request, $purchaseRfq);

        return response()->json(['data' => $action->execute($purchaseRfq)]);
    }

    public function award(
        AwardPurchaseRfqRequest $request,
        PurchaseRfq $purchaseRfq,
        AwardPurchaseRfqAction $action,
    ): JsonResponse {
        $this->ensureRfqInScope($request, $purchaseRfq);

        $updated = $action->execute($purchaseRfq, $request->validated(), Auth::id());

        return (new PurchaseRfqResource($updated->load($this->detailRelations())))->response();
    }

    public function cancel(
        CancelPurchaseRfqRequest $request,
        PurchaseRfq $purchaseRfq,
        CancelPurchaseRfqAction $action,
    ): JsonResponse {
        $this->ensureRfqInScope($request, $purchaseRfq);

        $updated = $action->execute($purchaseRfq, $request->validated(), Auth::id());

        return (new PurchaseRfqResource($updated->load($this->detailRelations())))->response();
    }

    /**
     * @return array<string, class-string<Model>>
     */
    protected function payloadReferences(): array
    {
        return [
            'purchase_request_id' => PurchaseRequest::class,
            'supplier_id' => Supplier::class,
            'items.*.product_id' => Product::class,
            'suppliers.*.supplier_id' => Supplier::class,
        ];
    }

    private function normalizeSupplierPayload(Request $request): void
    {
        $payload = $request->all();

        if (! array_key_exists('suppliers', $payload)
            && isset($payload['supplier_ids'])
            && is_array($payload['supplier_ids'])) {
            $payload['suppliers'] = array_map(
                static fn (mixed $id): array => ['supplier_id' => $id],
                $payload['supplier_ids'],
            );
            unset($payload['supplier_ids']);
        }

        if (isset($payload['suppliers']) && is_array($payload['suppliers'])) {
            $payload['suppliers'] = array_map(
                static fn (mixed $supplier): mixed => is_array($supplier) ? $supplier : ['supplier_id' => $supplier],
                $payload['suppliers'],
            );
        }

        $request->merge($payload);
    }

    private function ensureRfqInScope(Request $request, PurchaseRfq $purchaseRfq): void
    {
        $this->abortUnlessCompanyInScope($request, (int) $purchaseRfq->company_id);
        $this->abortUnlessBranchInScope($purchaseRfq->branch_id !== null ? (int) $purchaseRfq->branch_id : null);
    }

    /**
     * @return array<int, string>
     */
    private function detailRelations(): array
    {
        return [
            'branch:id,ulid,name',
            'purchaseRequest:id,ulid,pr_number,status',
            'awardedSupplier:id,ulid,name',
            'awardedPurchaseOrder:id,ulid,po_number,status',
            'creator:id,name',
            'updater:id,name',
            'items.product:id,ulid,code,name',
            'items.unit:id,name,symbol',
            'suppliers.supplier:id,ulid,name,email',
            'quotes',
        ];
    }

    private function ensurePayloadInBranchScope(Request $request): void
    {
        $branchId = $this->resolveBranchScope(null);

        if ($branchId === null) {
            return;
        }

        $payload = $request->all();
        $requestedBranchId = StrictPositiveInt::coerce($payload['branch_id'] ?? null);

        if ($requestedBranchId !== null && $requestedBranchId !== $branchId) {
            throw $this->branchScopeForbidden();
        }

        $this->assertReferenceInBranch($payload['purchase_request_id'] ?? null, PurchaseRequest::class, $branchId);
        $this->assertReferenceInBranch($payload['supplier_id'] ?? null, Supplier::class, $branchId);
        $this->assertReferenceInBranch($payload['warehouse_id'] ?? null, Warehouse::class, $branchId);

        foreach ((array) ($payload['items'] ?? []) as $item) {
            if (is_array($item)) {
                $this->assertReferenceInBranch($item['product_id'] ?? null, Product::class, $branchId);
            }
        }

        foreach ((array) ($payload['suppliers'] ?? []) as $supplier) {
            if (is_array($supplier)) {
                $this->assertReferenceInBranch($supplier['supplier_id'] ?? null, Supplier::class, $branchId);
            }
        }
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function assertReferenceInBranch(mixed $id, string $modelClass, int $branchId): void
    {
        $coerced = StrictPositiveInt::coerce($id);

        if ($coerced === null) {
            return;
        }

        $record = $modelClass::query()->whereKey($coerced)->first(['id', 'branch_id']);

        if ($record === null) {
            return;
        }

        $recordBranchId = $record->getAttribute('branch_id');

        if ($recordBranchId !== null && (int) $recordBranchId !== $branchId) {
            throw $this->branchScopeForbidden();
        }
    }

    private function branchScopeForbidden(): ApiErrorException
    {
        return ApiErrorException::translated(403, 'purchase_rfq.scope_forbidden', 'purchase_rfq.scope_forbidden');
    }
}

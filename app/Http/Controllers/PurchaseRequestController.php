<?php

namespace App\Http\Controllers;

use App\Actions\PurchaseRequests\ExportPurchaseRequestsAction;
use App\Actions\PurchaseRequests\IndexPurchaseRequestsAction;
use App\Actions\PurchaseRequests\SyncPurchaseRequestItemsAction;
use App\DTOs\PurchaseRequests\UpdatePurchaseRequestData;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\PurchaseRequests\ExportPurchaseRequestRequest;
use App\Http\Requests\PurchaseRequests\IndexPurchaseRequestRequest;
use App\Http\Requests\PurchaseRequests\StorePurchaseRequestRequest;
use App\Http\Requests\PurchaseRequests\UpdatePurchaseRequestRequest;
use App\Http\Resources\PurchaseRequests\PurchaseRequestCollection;
use App\Http\Resources\PurchaseRequests\PurchaseRequestResource;
use App\Models\Employee;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Services\Budget\BudgetCommitmentChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PurchaseRequestController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use StoresItemsInTransaction;

    public function index(IndexPurchaseRequestRequest $request, IndexPurchaseRequestsAction $action): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        $purchaseRequests = $action->execute($request, $this->activeCompanyId($request));

        return (new PurchaseRequestCollection($purchaseRequests))->response();
    }

    public function store(
        StorePurchaseRequestRequest $request,
        SyncPurchaseRequestItemsAction $syncItems,
        BudgetCommitmentChecker $budgetChecker,
    ): JsonResponse {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->enforceBranchOnStore($validated);
        $items = $validated['items'];
        unset($validated['items']);

        $validated['created_by'] = Auth::id();

        [$purchaseRequest, $budgetCheck] = DB::transaction(function () use ($validated, $items, $syncItems, $budgetChecker): array {
            $purchaseRequest = $this->storeWithSyncedItems(
                attributes: $validated,
                items: $items,
                creator: static fn (array $attributes): PurchaseRequest => PurchaseRequest::create($attributes),
                assignDocumentNumber: function (PurchaseRequest $purchaseRequest): void {
                    $this->assignSequentialDocumentNumber($purchaseRequest, 'pr_number', 'PR');
                },
                syncItems: function (PurchaseRequest $purchaseRequest, array $items) use ($syncItems): void {
                    $syncItems->execute($purchaseRequest, $items);
                },
            );

            $budgetCheck = $budgetChecker->evaluateForDocument($purchaseRequest);

            return [$purchaseRequest, $budgetCheck];
        });

        $purchaseRequest->load([
            'branch',
            'department',
            'requester',
            'approver',
            'creator',
            'items.product',
            'items.unit',
        ]);

        $resource = new PurchaseRequestResource($purchaseRequest);

        if ($budgetCheck['warnings'] !== []) {
            $resource->additional(['budget_warnings' => $budgetCheck['warnings']]);
        }

        return $resource->response()->setStatusCode(201);
    }

    public function show(PurchaseRequest $purchaseRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($purchaseRequest->branch_id);

        $purchaseRequest->load([
            'branch',
            'department',
            'requester',
            'approver',
            'creator',
            'items.product',
            'items.unit',
        ]);

        return (new PurchaseRequestResource($purchaseRequest))->response();
    }

    public function update(
        UpdatePurchaseRequestRequest $request,
        PurchaseRequest $purchaseRequest,
        SyncPurchaseRequestItemsAction $syncItems,
        BudgetCommitmentChecker $budgetChecker,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($purchaseRequest->branch_id);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);
        $items = $validated['items'] ?? null;
        unset($validated['items']);

        if (($validated['status'] ?? null) === 'approved' && $purchaseRequest->approved_at === null) {
            $validated['approved_by'] = Auth::id();
            $validated['approved_at'] = now()->toIso8601String();
        }

        $budgetCheck = DB::transaction(function () use ($purchaseRequest, $validated, $items, $syncItems, $budgetChecker): array {
            $wasDraft = $purchaseRequest->status === PurchaseRequest::STATUS_DRAFT;
            $originalDate = $purchaseRequest->request_date->toDateString();
            $originalAmount = (string) $purchaseRequest->estimated_amount;

            $this->updateWithSyncedItems(
                model: $purchaseRequest,
                attributes: $validated,
                items: $items,
                payloadResolver: static function (array $attributes): array {
                    return UpdatePurchaseRequestData::fromArray($attributes)->toArray();
                },
                syncItems: function (PurchaseRequest $purchaseRequest, array $items) use ($syncItems): void {
                    $syncItems->execute($purchaseRequest, $items);
                },
            );

            $purchaseRequest->refresh();
            $shouldCheck = ! in_array($purchaseRequest->status, ['cancelled', 'rejected'], true)
                && (
                    $wasDraft
                    || $items !== null
                    || $purchaseRequest->request_date->toDateString() !== $originalDate
                    || (string) $purchaseRequest->estimated_amount !== $originalAmount
                );

            return $shouldCheck
                ? $budgetChecker->evaluateForDocument($purchaseRequest)
                : ['warnings' => []];
        });

        $purchaseRequest->load([
            'branch',
            'department',
            'requester',
            'approver',
            'creator',
            'items.product',
            'items.unit',
        ]);

        $resource = new PurchaseRequestResource($purchaseRequest);

        if ($budgetCheck['warnings'] !== []) {
            $resource->additional(['budget_warnings' => $budgetCheck['warnings']]);
        }

        return $resource->response();
    }

    public function destroy(PurchaseRequest $purchaseRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($purchaseRequest->branch_id);

        return $this->destroyModel($purchaseRequest);
    }

    public function export(ExportPurchaseRequestRequest $request, ExportPurchaseRequestsAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    protected function payloadReferences(): array
    {
        return [
            'requested_by' => Employee::class,
            'items.*.product_id' => Product::class,
        ];
    }
}

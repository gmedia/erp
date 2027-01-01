<?php

namespace App\Http\Controllers;

use App\Actions\DocumentEmails\SendBusinessDocumentEmailAction;
use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\Actions\PurchaseOrders\ExportPurchaseOrdersAction;
use App\Actions\PurchaseOrders\IndexPurchaseOrdersAction;
use App\Actions\PurchaseOrders\ListBillablePurchaseOrderItemOptionsAction;
use App\Actions\PurchaseOrders\ListPurchaseOrderItemOptionsAction;
use App\Actions\PurchaseOrders\SyncPurchaseOrderItemsAction;
use App\DTOs\PurchaseOrders\UpdatePurchaseOrderData;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Controllers\Concerns\SendsDocumentEmail;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\PurchaseOrders\ExportPurchaseOrderRequest;
use App\Http\Requests\PurchaseOrders\IndexPurchaseOrderRequest;
use App\Http\Requests\PurchaseOrders\StorePurchaseOrderRequest;
use App\Http\Requests\PurchaseOrders\UpdatePurchaseOrderRequest;
use App\Http\Resources\PurchaseOrders\PurchaseOrderCollection;
use App\Http\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequestItem;
use App\Models\Supplier;
use App\Models\TaxRule;
use App\Services\Budget\BudgetCommitmentChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PurchaseOrderController extends Controller
{
    use EnforcesBranchRecordScope;
    use LoadsResourceRelations;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use RespondsWithDocumentPdf;
    use SendsDocumentEmail;
    use StoresItemsInTransaction;

    public function index(IndexPurchaseOrderRequest $request, IndexPurchaseOrdersAction $action): JsonResponse
    {
        $purchaseOrders = $action->execute($request, $this->resolveBranchFromRequest($request), $this->activeCompanyId($request));

        return (new PurchaseOrderCollection($purchaseOrders))->response();
    }

    public function store(
        StorePurchaseOrderRequest $request,
        SyncPurchaseOrderItemsAction $syncItems,
        BudgetCommitmentChecker $budgetChecker,
    ): JsonResponse {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->ensureWarehouseInAllowedBranch($validated['warehouse_id'] ?? null, $this->resolveBranchScope(null));

        $items = $validated['items'];
        unset($validated['items']);

        $validated['created_by'] = Auth::id();

        [$purchaseOrder, $budgetCheck] = DB::transaction(function () use ($validated, $items, $syncItems, $budgetChecker): array {
            $purchaseOrder = $this->storeWithSyncedItems(
                attributes: $validated,
                items: $items,
                creator: static fn (array $attributes): PurchaseOrder => PurchaseOrder::create($attributes),
                assignDocumentNumber: function (PurchaseOrder $purchaseOrder): void {
                    $this->assignSequentialDocumentNumber($purchaseOrder, 'po_number', 'PO');
                },
                syncItems: function (PurchaseOrder $purchaseOrder, array $items) use ($syncItems): void {
                    $syncItems->execute($purchaseOrder, $items);
                },
            );

            $budgetCheck = $budgetChecker->evaluateForDocument($purchaseOrder);

            return [$purchaseOrder, $budgetCheck];
        });

        $resource = new PurchaseOrderResource($this->loadResourceRelations($purchaseOrder));

        if ($budgetCheck['warnings'] !== []) {
            $resource->additional(['budget_warnings' => $budgetCheck['warnings']]);
        }

        return $resource->response()->setStatusCode(201);
    }

    public function show(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensurePurchaseOrderInAllowedBranch($purchaseOrder, $this->resolveBranchScope(null));

        return (new PurchaseOrderResource($this->loadResourceRelations($purchaseOrder)))->response();
    }

    public function update(
        UpdatePurchaseOrderRequest $request,
        PurchaseOrder $purchaseOrder,
        SyncPurchaseOrderItemsAction $syncItems,
        BudgetCommitmentChecker $budgetChecker,
    ): JsonResponse {
        $this->ensurePurchaseOrderInAllowedBranch($purchaseOrder, $this->resolveBranchScope(null));

        $validated = $request->validated();
        $this->ensureWarehouseInAllowedBranch($validated['warehouse_id'] ?? null, $this->resolveBranchScope(null));

        $items = $validated['items'] ?? null;
        unset($validated['items']);

        if (($validated['status'] ?? null) === 'confirmed' && $purchaseOrder->approved_at === null) {
            $validated['approved_by'] = Auth::id();
            $validated['approved_at'] = now()->toIso8601String();
        }

        $budgetCheck = DB::transaction(function () use ($purchaseOrder, $validated, $items, $syncItems, $budgetChecker): array {
            $wasDraft = $purchaseOrder->status === PurchaseOrder::STATUS_DRAFT;
            $originalDate = $purchaseOrder->order_date->toDateString();
            $originalTotal = (string) $purchaseOrder->grand_total;

            $this->updateWithSyncedItems(
                model: $purchaseOrder,
                attributes: $validated,
                items: $items,
                payloadResolver: static function (array $attributes): array {
                    return UpdatePurchaseOrderData::fromArray($attributes)->toArray();
                },
                syncItems: function (PurchaseOrder $purchaseOrder, array $items) use ($syncItems): void {
                    $syncItems->execute($purchaseOrder, $items);
                },
            );

            $purchaseOrder->refresh();
            $shouldCheck = ! in_array($purchaseOrder->status, ['cancelled', 'rejected', 'closed'], true)
                && (
                    $wasDraft
                    || $items !== null
                    || $purchaseOrder->order_date->toDateString() !== $originalDate
                    || (string) $purchaseOrder->grand_total !== $originalTotal
                );

            return $shouldCheck
                ? $budgetChecker->evaluateForDocument($purchaseOrder)
                : ['warnings' => []];
        });

        $resource = new PurchaseOrderResource($this->loadResourceRelations($purchaseOrder));

        if ($budgetCheck['warnings'] !== []) {
            $resource->additional(['budget_warnings' => $budgetCheck['warnings']]);
        }

        return $resource->response();
    }

    public function destroy(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensurePurchaseOrderInAllowedBranch($purchaseOrder, $this->resolveBranchScope(null));

        return $this->destroyModel($purchaseOrder);
    }

    public function pdf(Request $request, PurchaseOrder $purchaseOrder, ExportBusinessDocumentPdfAction $action): Response
    {
        $this->ensurePurchaseOrderInAllowedBranch($purchaseOrder, $this->resolveBranchScope(null));

        return $this->documentPdfResponse($request, $action->execute($purchaseOrder));
    }

    public function sendEmail(Request $request, PurchaseOrder $purchaseOrder, SendBusinessDocumentEmailAction $action): JsonResponse
    {
        $this->ensurePurchaseOrderInAllowedBranch($purchaseOrder, $this->resolveBranchScope(null));

        return $this->documentEmailResponse($request, $purchaseOrder, $action);
    }

    public function itemOptions(
        PurchaseOrder $purchaseOrder,
        ListPurchaseOrderItemOptionsAction $action,
        ListBillablePurchaseOrderItemOptionsAction $billableAction,
        Request $request,
    ): JsonResponse {
        $search = $request->string('search')->toString() ?: null;
        $currentLineId = $request->integer('current_line_id') ?: null;

        // `for=supplier_bill`: sisa dihitung dari kuantitas yang belum ditagih (#1960).
        $options = $request->string('for')->toString() === 'supplier_bill'
            ? $billableAction->execute($purchaseOrder, $search, $currentLineId, $request->integer('supplier_bill_id') ?: null)
            : $action->execute($purchaseOrder, $search, $currentLineId, $request->integer('goods_receipt_id') ?: null);

        return response()->json(['data' => $options]);
    }

    public function export(ExportPurchaseOrderRequest $request, ExportPurchaseOrdersAction $action): JsonResponse
    {
        return $action->executeForBranch($request, $this->resolveBranchFromRequest($request), ['company_id' => $this->activeCompanyId($request)]);
    }

    protected function resourceRelations(): array
    {
        return ['supplier', 'warehouse', 'approver', 'creator', 'items.product', 'items.unit', 'items.taxRule'];
    }

    protected function payloadReferences(): array
    {
        return [
            'supplier_id' => Supplier::class,
            'items.*.product_id' => Product::class,
            'items.*.purchase_request_item_id' => PurchaseRequestItem::class,
            'items.*.tax_rule_id' => TaxRule::class,
        ];
    }
}

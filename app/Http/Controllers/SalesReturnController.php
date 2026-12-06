<?php

namespace App\Http\Controllers;

use App\Actions\SalesReturns\CancelSalesReturnAction;
use App\Actions\SalesReturns\ConfirmSalesReturnAction;
use App\Actions\SalesReturns\SaveSalesReturnDraftAction;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Models\DeliveryOrder;
use App\Models\SalesReturn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Retur penjualan O2C (T1B-PR8). URL publik memakai `ulid` (Rule 10).
 *
 * Otorisasi cabang sama dengan surat jalan: cabang di luar cabang user -> 404 sebelum validasi payload.
 */
class SalesReturnController extends Controller
{
    use DeletesOnlyDraftDocuments;
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchScope($request->integer('branch_id') ?: null);

        $returns = SalesReturn::query()
            ->with(['customer', 'branch', 'warehouse', 'items.product'])
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when(is_string($request->input('status')) && $request->input('status') !== '', fn ($q) => $q->where('status', (string) $request->input('status')))
            ->orderByDesc('return_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($returns);
    }

    public function store(Request $request, DeliveryOrder $delivery_order, SaveSalesReturnDraftAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($delivery_order->branch_id, $this->resolveBranchScope(null));

        $validated = $this->validatedPayload($request);
        $items = $validated['items'];
        unset($validated['items']);

        $return = $action->create($delivery_order, $validated, $items, $request->user()?->id);

        return $this->present($return, 201);
    }

    public function show(SalesReturn $sales_return): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        return $this->present($sales_return);
    }

    public function update(Request $request, SalesReturn $sales_return, SaveSalesReturnDraftAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        $validated = $this->validatedPayload($request, partial: true);
        $items = $validated['items'] ?? null;
        unset($validated['items']);

        return $this->present($action->update($sales_return, $validated, $items));
    }

    public function destroy(SalesReturn $sales_return): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        return $this->destroyDraftDocument($sales_return);
    }

    public function confirm(Request $request, SalesReturn $sales_return, ConfirmSalesReturnAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->execute($sales_return, $request->user()?->id));
    }

    public function cancel(Request $request, SalesReturn $sales_return, CancelSalesReturnAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_return->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->execute($sales_return, $request->user()?->id));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedPayload(Request $request, bool $partial = false): array
    {
        $itemRules = [
            'items.*.delivery_order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:9999999999999.99'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];

        // Update parsial: header bersifat opsional (`sometimes`), baris tetap wajib bila array dikirim.
        $headerRules = $partial
            ? ['return_date' => ['sometimes', 'date'], 'reason' => ['sometimes', 'string', 'max:255']]
            : ['return_date' => ['required', 'date'], 'reason' => ['required', 'string', 'max:255']];

        $rules = [
            ...$headerRules,
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => [$partial ? 'sometimes' : 'required', 'array', 'min:1'],
            ...$itemRules,
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    private function present(SalesReturn $return, int $status = 200): JsonResponse
    {
        $return->load(['customer', 'branch', 'warehouse', 'items.product']);

        return response()->json(['data' => $return->toArray()], $status);
    }
}

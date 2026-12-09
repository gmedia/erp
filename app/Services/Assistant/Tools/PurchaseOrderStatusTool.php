<?php

namespace App\Services\Assistant\Tools;

use App\Exceptions\ApiErrorException;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;

/**
 * Tool F1 Asisten: status Purchase Order dalam cabang yang boleh diakses user.
 *
 * PO tidak punya branch_id; cabangnya berasal dari warehouse.branch_id. Cakupan
 * memakai BranchScopeResolver mode strict. Hanya kolom allowlist yang diproyeksikan;
 * catatan (notes) dipotong ke batas teks bebas.
 */
final class PurchaseOrderStatusTool extends AbstractBranchListTool
{
    public function name(): string
    {
        return 'purchase_order_status';
    }

    public function description(): string
    {
        return 'Look up purchase orders the user is allowed to see and return their status. Supports a free-text '
            . 'search over PO number, supplier and warehouse names, plus exact filters for PO number, status, branch '
            . 'and warehouse. Returns a limited list of PO summaries.';
    }

    public function permissionsAny(): array
    {
        return ['purchase_order'];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->resolveBranch($user, $args);
        $limit = $this->clampLimit($args);

        $query = PurchaseOrder::query()->with(['supplier:id,name', 'warehouse:id,name,branch_id', 'warehouse.branch:id,name']);
        $this->scopeToUserCompany($query, $user, 'purchase_orders.company_id');

        if ($branchId !== null) {
            $query->whereHas('warehouse', fn ($warehouse) => $warehouse->where('branch_id', $branchId));
        }

        if (isset($args['warehouse_id'])) {
            $this->assertWarehouseInScope((int) $args['warehouse_id'], $branchId, $user);
            $query->where('warehouse_id', (int) $args['warehouse_id']);
        }

        $search = $this->searchTerm($args);

        if ($search !== '') {
            $pattern = $this->likePattern($search);
            $query->where(function ($builder) use ($pattern): void {
                $builder->where('po_number', 'like', $pattern)
                    ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', $pattern))
                    ->orWhereHas('warehouse', fn ($warehouse) => $warehouse->where('name', 'like', $pattern));
            });
        }

        $this->applyExactFilters($query, $args, ['po_number', 'status']);

        $rows = $this->collectRows($query, $limit, fn (PurchaseOrder $purchaseOrder): array => [
            'po_number' => (string) $purchaseOrder->po_number,
            'supplier_name' => $purchaseOrder->supplier->name,
            'warehouse_name' => $purchaseOrder->warehouse->name,
            'branch_name' => $purchaseOrder->warehouse->branch->name,
            'status' => (string) $purchaseOrder->status,
            'order_date' => $purchaseOrder->order_date->toDateString(),
            'grand_total' => (string) $purchaseOrder->grand_total,
            'currency' => (string) $purchaseOrder->currency,
            'notes' => ToolInvocationResult::truncateUntrustedText($purchaseOrder->notes),
        ]);

        return $this->listResult('purchase_orders', $rows, $args);
    }

    protected function filterProperties(): array
    {
        return array_merge(
            $this->searchStatusProperties(
                'Free-text search over PO number, supplier name or warehouse name.',
                'Purchase order status filter, for example draft or approved.',
            ),
            [
                'po_number' => [
                    'type' => 'string',
                    'description' => 'Exact purchase order number.',
                ],
                'branch_id' => $this->branchIdProperty(),
                'warehouse_id' => [
                    'type' => 'integer',
                    'description' => 'Warehouse to filter by. Must belong to the user\'s own branch unless the user can view all branches.',
                ],
            ],
        );
    }

    /**
     * Gudang di luar cabang yang diizinkan ditolak dengan 403 (sama seperti branch_id).
     *
     * @throws ApiErrorException 403
     */
    private function assertWarehouseInScope(int $warehouseId, ?int $allowedBranchId, User $user): void
    {
        $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'branch_id']);
        $companyBranchIds = $this->assistantBranchIds($user);

        // Gudang harus milik cabang yang diizinkan; tanpa cabang efektif, tetap dalam perusahaan user.
        $outOfScope = $warehouse === null
            || ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId)
            || ($companyBranchIds !== null && ! in_array((int) $warehouse->branch_id, $companyBranchIds, true));

        if ($outOfScope) {
            throw ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
        }
    }
}

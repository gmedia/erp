<?php

namespace App\Services\Assistant\Tools;

use App\Exceptions\ApiErrorException;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Access\BranchScopeResolver;

/**
 * Tool F1 Asisten: status Purchase Order dalam cabang yang boleh diakses user.
 *
 * PO tidak punya branch_id; cabangnya berasal dari warehouse.branch_id. Cakupan
 * memakai BranchScopeResolver mode strict. Hanya kolom allowlist yang diproyeksikan;
 * catatan (notes) dipotong ke batas teks bebas.
 */
final class PurchaseOrderStatusTool extends AbstractAssistantTool
{
    private const MAX_LIMIT = 50;

    private const DEFAULT_LIMIT = 20;

    public function __construct(private readonly BranchScopeResolver $branchScope) {}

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

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'search' => [
                    'type' => 'string',
                    'description' => 'Free-text search over PO number, supplier name or warehouse name.',
                ],
                'po_number' => [
                    'type' => 'string',
                    'description' => 'Exact purchase order number.',
                ],
                'status' => [
                    'type' => 'string',
                    'description' => 'Purchase order status filter, for example draft or approved.',
                ],
                'branch_id' => [
                    'type' => 'integer',
                    'description' => 'Branch to filter by. Must be the user\'s own branch unless the user can view all branches.',
                ],
                'warehouse_id' => [
                    'type' => 'integer',
                    'description' => 'Warehouse to filter by. Must belong to the user\'s own branch unless the user can view all branches.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                    'description' => 'Maximum number of rows to return (1-50, default 20).',
                ],
            ],
        ];
    }

    public function permissionsAny(): array
    {
        return ['purchase_order'];
    }

    public function scopeMode(): string
    {
        return 'branch';
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->branchScope->resolve(
            $user,
            isset($args['branch_id']) ? (int) $args['branch_id'] : null,
            strict: true,
        );

        $limit = min(max((int) ($args['limit'] ?? self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);

        $query = PurchaseOrder::query()->with(['supplier:id,name', 'warehouse:id,name,branch_id', 'warehouse.branch:id,name']);

        if ($branchId !== null) {
            $query->whereHas('warehouse', fn ($warehouse) => $warehouse->where('branch_id', $branchId));
        }

        if (isset($args['warehouse_id'])) {
            $this->assertWarehouseInScope((int) $args['warehouse_id'], $branchId);
            $query->where('warehouse_id', (int) $args['warehouse_id']);
        }

        $search = isset($args['search']) ? trim((string) $args['search']) : '';

        if ($search !== '') {
            $pattern = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(function ($builder) use ($pattern): void {
                $builder->where('po_number', 'like', $pattern)
                    ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', $pattern))
                    ->orWhereHas('warehouse', fn ($warehouse) => $warehouse->where('name', 'like', $pattern));
            });
        }

        if (isset($args['po_number']) && $args['po_number'] !== '') {
            $query->where('po_number', (string) $args['po_number']);
        }

        if (isset($args['status']) && $args['status'] !== '') {
            $query->where('status', (string) $args['status']);
        }

        $rows = $query
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (PurchaseOrder $purchaseOrder): array => [
                'po_number' => (string) $purchaseOrder->po_number,
                'supplier_name' => $purchaseOrder->supplier->name,
                'warehouse_name' => $purchaseOrder->warehouse->name,
                'branch_name' => $purchaseOrder->warehouse->branch->name,
                'status' => (string) $purchaseOrder->status,
                'order_date' => $purchaseOrder->order_date->toDateString(),
                'grand_total' => (string) $purchaseOrder->grand_total,
                'currency' => (string) $purchaseOrder->currency,
                'notes' => ToolInvocationResult::truncateUntrustedText($purchaseOrder->notes),
            ])
            ->values()
            ->all();

        return new ToolInvocationResult(
            data: ['purchase_orders' => $rows],
            rowCount: count($rows),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * Gudang di luar cabang yang diizinkan ditolak dengan 403 (sama seperti branch_id).
     */
    private function assertWarehouseInScope(int $warehouseId, ?int $allowedBranchId): void
    {
        if ($allowedBranchId === null) {
            return;
        }

        $warehouseBranchId = Warehouse::query()->whereKey($warehouseId)->value('branch_id');

        if ($warehouseBranchId !== $allowedBranchId) {
            throw ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
        }
    }
}

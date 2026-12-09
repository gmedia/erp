<?php

namespace App\Services\Assistant\Tools;

use App\Actions\StockMonitor\IndexStockMonitorAction;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\StockMonitor\IndexStockMonitorRequest;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;

/**
 * Stok on hand per produk dan gudang, dibatasi ke cabang yang boleh diakses user.
 */
final class StockOnHandTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    private const DEFAULT_LIMIT = 20;

    private const MAX_LIMIT = 50;

    public function __construct(
        private readonly IndexStockMonitorAction $action,
        private readonly ToolRequestFactory $requests,
    ) {}

    public function name(): string
    {
        return 'stock_on_hand';
    }

    public function description(): string
    {
        return 'List current stock on hand per product and warehouse, limited to the branches the user may access. '
            . 'Optional filters: branch, warehouse, and a text search over product, warehouse, and category names.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'search' => [
                    'type' => 'string',
                    'description' => 'Text search over product, warehouse, and category names (max 255 chars).',
                ],
                'branch_id' => [
                    'type' => 'integer',
                    'description' => 'Branch ID. Must be within the user\'s allowed branches.',
                ],
                'warehouse_id' => [
                    'type' => 'integer',
                    'description' => 'Warehouse ID. Must belong to an allowed branch.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'description' => 'Maximum rows to return (1-50, default 20).',
                ],
            ],
        ];
    }

    public function permissionsAny(): array
    {
        return ['stock_monitor'];
    }

    public function scopeMode(): string
    {
        return 'branch';
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $requestedBranchId = isset($args['branch_id']) ? (int) $args['branch_id'] : null;
        $branchId = $this->resolveStrictBranch($user, $requestedBranchId);

        $companyId = $this->assistantCompanyId($user);

        if (isset($args['warehouse_id'])) {
            $this->assertWarehouseInBranch((int) $args['warehouse_id'], $branchId, $this->assistantBranchIds($user));
        }

        $limit = min(max((int) ($args['limit'] ?? self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);

        $requestArgs = array_filter([
            'search' => $args['search'] ?? null,
            'branch_id' => $branchId,
            'warehouse_id' => $args['warehouse_id'] ?? null,
            'per_page' => $limit,
        ], static fn (mixed $value): bool => $value !== null);

        /** @var IndexStockMonitorRequest $request */
        $request = $this->requests->make(IndexStockMonitorRequest::class, $requestArgs, $user);

        $result = $this->action->execute($request, $companyId);
        $rows = $this->projectRows($result['stocks']);

        return new ToolInvocationResult(
            data: [
                'rows' => $rows,
                'summary' => [
                    'total_items' => (int) $result['summary']['total_items'],
                    'total_quantity' => (string) $result['summary']['total_quantity'],
                ],
            ],
            rowCount: count($rows),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * Warehouse yang bukan milik cabang efektif ditolak. Tanpa cabang efektif
     * (view_all_branches) gudang apa pun boleh dipakai.
     *
     * @param  list<int>|null  $companyBranchIds  cabang yang diizinkan user di perusahaannya
     *
     * @throws ApiErrorException 403
     */
    private function assertWarehouseInBranch(int $warehouseId, ?int $branchId, ?array $companyBranchIds): void
    {
        $warehouse = Warehouse::query()->find($warehouseId, ['id', 'branch_id']);

        if ($warehouse === null) {
            throw ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
        }

        // Gudang cabang di luar perusahaan user (atau cabang yang diizinkan) ditolak walau view_all_branches.
        if ($companyBranchIds !== null && ! in_array((int) $warehouse->branch_id, $companyBranchIds, true)) {
            throw ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
        }

        if ($branchId !== null && (int) $warehouse->branch_id !== $branchId) {
            throw ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
        }
    }

    /**
     * Hanya kolom allowlist; teks bebas dipotong.
     *
     * @param  iterable<int, StockMovement>  $stocks
     * @return list<array<string, mixed>>
     */
    private function projectRows(iterable $stocks): array
    {
        $rows = [];

        foreach ($stocks as $stock) {
            $rows[] = [
                'product_code' => ToolInvocationResult::truncateUntrustedText((string) $stock->product->code, 64),
                'product_name' => ToolInvocationResult::truncateUntrustedText((string) $stock->product->name),
                'warehouse_name' => ToolInvocationResult::truncateUntrustedText((string) $stock->warehouse->name),
                'branch_name' => ToolInvocationResult::truncateUntrustedText((string) $stock->warehouse->branch?->name),
                'quantity_on_hand' => (string) $stock->getAttribute('quantity_on_hand'),
                'unit' => ToolInvocationResult::truncateUntrustedText((string) $stock->product->unit->symbol, 16),
            ];
        }

        return $rows;
    }
}

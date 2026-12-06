<?php

namespace App\Services\Assistant\Tools;

use App\Models\SalesOrder;
use App\Models\User;

/**
 * Tool F1 Asisten: status Sales Order dalam cabang yang boleh diakses user.
 *
 * SalesOrder punya branch_id langsung, sehingga cakupan cabang memakai kolom itu.
 * Hanya kolom allowlist yang diproyeksikan. Identitas pelanggan (email, telepon,
 * NPWP, alamat) TIDAK diproyeksikan; hanya nama pelanggan.
 */
final class SalesOrderStatusTool extends AbstractBranchListTool
{
    public function name(): string
    {
        return 'sales_order_status';
    }

    public function description(): string
    {
        return 'Look up sales orders the user is allowed to see and return their status. Supports a free-text '
            . 'search over order number and customer name, plus exact filters for order number, status and branch. '
            . 'Returns a limited list of sales order summaries.';
    }

    public function permissionsAny(): array
    {
        return ['sales_order'];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->resolveBranch($user, $args);
        $limit = $this->clampLimit($args);

        $query = SalesOrder::query()->with(['customer:id,name', 'branch:id,name']);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $search = $this->searchTerm($args);

        if ($search !== '') {
            $pattern = $this->likePattern($search);
            $query->where(function ($builder) use ($pattern): void {
                $builder->where('order_number', 'like', $pattern)
                    ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $pattern));
            });
        }

        if (isset($args['so_number']) && $args['so_number'] !== '') {
            $query->where('order_number', (string) $args['so_number']);
        }

        $this->applyExactFilters($query, $args, ['status']);

        $rows = $this->collectRows($query, $limit, fn (SalesOrder $salesOrder): array => [
            'so_number' => (string) $salesOrder->order_number,
            'customer_name' => ToolInvocationResult::truncateUntrustedText($salesOrder->customer->name),
            'branch_name' => ToolInvocationResult::truncateUntrustedText($salesOrder->branch->name),
            'status' => (string) $salesOrder->status,
            'order_date' => $salesOrder->order_date->toDateString(),
            'expected_delivery_date' => $salesOrder->expected_delivery_date?->toDateString(),
            'grand_total' => (string) $salesOrder->grand_total,
            'currency' => (string) $salesOrder->currency,
            'notes' => ToolInvocationResult::truncateUntrustedText($salesOrder->notes),
        ]);

        return $this->listResult('sales_orders', $rows, $args);
    }

    protected function filterProperties(): array
    {
        return [
            'search' => [
                'type' => 'string',
                'description' => 'Free-text search over sales order number or customer name.',
            ],
            'so_number' => [
                'type' => 'string',
                'description' => 'Exact sales order number.',
            ],
            'status' => [
                'type' => 'string',
                'description' => 'Sales order status filter, for example draft, confirmed or delivered.',
            ],
            'branch_id' => [
                'type' => 'integer',
                'description' => 'Branch to filter by. Must be the user\'s own branch unless the user can view all branches.',
            ],
        ];
    }
}

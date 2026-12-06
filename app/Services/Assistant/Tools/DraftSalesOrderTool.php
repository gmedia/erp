<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Draft pesanan penjualan (prefill `/sales-orders`). Pelanggan dibatasi cabang user;
 * hanya id dan nama yang masuk prefill. Tidak menulis apa pun.
 */
final class DraftSalesOrderTool extends AbstractDraftActionTool
{
    public function name(): string
    {
        return 'draft_sales_order';
    }

    public function description(): string
    {
        return 'Prepare a sales order DRAFT (customer, delivery date, items with prices) for the user to review and submit in the form. '
            . 'Does not save anything. Customers and products are matched within the user\'s branch.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'customer_query' => ['type' => 'string', 'description' => 'Customer name in the user\'s branch (max 100 chars).'],
                'delivery_date' => ['type' => 'string', 'description' => 'Expected delivery date, format Y-m-d.'],
                'notes' => ['type' => 'string', 'description' => 'Notes for the user to review (max 1000 chars).'],
                'items' => [
                    'type' => 'array',
                    'maxItems' => self::MAX_ITEMS,
                    'description' => 'Items to order (max 20).',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'product_query' => ['type' => 'string', 'description' => 'Product code or name.'],
                            'quantity' => ['type' => 'number', 'description' => 'Positive quantity.'],
                            'unit_price' => ['type' => 'number', 'description' => 'Unit price (optional; defaults to the product selling price).'],
                        ],
                        'required' => ['product_query', 'quantity'],
                    ],
                ],
            ],
        ];
    }

    public function permissionsAny(): array
    {
        return ['sales_order.create'];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->effectiveBranch($user);
        $warnings = [];

        $customer = $this->matchCustomer($args['customer_query'] ?? null, $branchId);
        $this->addMatchWarning($warnings, $customer['status'], $args['customer_query'] ?? null, 'Pelanggan', 'Pilih pelanggan di formulir.');

        $deliveryDate = $this->sanitizeDate($args['delivery_date'] ?? null);

        if (($args['delivery_date'] ?? null) !== null && $deliveryDate === null) {
            $warnings[] = 'Tanggal pengiriman tidak valid (format Y-m-d). Isi di formulir.';
        }

        $notes = ToolInvocationResult::truncateUntrustedText($args['notes'] ?? null, self::NOTES_MAX);

        [$items, $itemSummary] = $this->resolveProductItems($args, $branchId, $warnings, withUnitPrice: true);

        $prefill = [
            'branch_id' => $branchId,
            'customer_id' => $customer['item']['id'] ?? null,
            'expected_delivery_date' => $deliveryDate,
            'notes' => $notes !== '' ? $notes : null,
            'items' => $items,
        ];

        $summaryLines = array_values(array_filter([
            $customer['item'] !== null ? 'Pelanggan: ' . $customer['item']['name'] : null,
            $deliveryDate !== null ? 'Pengiriman: ' . $deliveryDate : null,
            ...$itemSummary,
        ]));

        return $this->draftResult($prefill, $summaryLines, $warnings, $args);
    }

    protected function draftType(): string
    {
        return 'sales_order';
    }

    protected function targetRoute(): string
    {
        return '/sales-orders';
    }

    protected function draftTitle(): string
    {
        return 'Draf pesanan penjualan';
    }
}

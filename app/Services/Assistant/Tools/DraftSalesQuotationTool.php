<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Draft penawaran penjualan (prefill `/sales-quotations`). Pelanggan dibatasi cabang user;
 * hanya id dan nama yang masuk prefill. Tidak menulis apa pun.
 */
final class DraftSalesQuotationTool extends AbstractDraftActionTool
{
    public function name(): string
    {
        return 'draft_sales_quotation';
    }

    public function description(): string
    {
        return 'Prepare a sales quotation DRAFT (customer, validity date, items with prices) for the user to review and submit in the form. '
            . 'Does not save anything. Customers and products are matched within the user\'s branch.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'customer_query' => ['type' => 'string', 'description' => 'Customer name in the user\'s branch (max 100 chars).'],
                'valid_until' => ['type' => 'string', 'description' => 'Quotation valid-until date, format Y-m-d.'],
                'notes' => ['type' => 'string', 'description' => 'Notes for the user to review (max 1000 chars).'],
                'items' => [
                    'type' => 'array',
                    'maxItems' => self::MAX_ITEMS,
                    'description' => 'Items to quote (max 20).',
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
        return ['sales_quotation.create'];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->effectiveBranch($user);
        $warnings = [];

        $customer = $this->matchCustomer($args['customer_query'] ?? null, $branchId);
        $this->addMatchWarning($warnings, $customer['status'], $args['customer_query'] ?? null, 'Pelanggan', 'Pilih pelanggan di formulir.');

        $validUntil = $this->sanitizeDate($args['valid_until'] ?? null);

        if (($args['valid_until'] ?? null) !== null && $validUntil === null) {
            $warnings[] = 'Tanggal berlaku tidak valid (format Y-m-d). Isi di formulir.';
        }

        $notes = ToolInvocationResult::truncateUntrustedText($args['notes'] ?? null, self::NOTES_MAX);

        [$items, $itemSummary] = $this->resolveProductItems($args, $branchId, $warnings, withUnitPrice: true);

        $prefill = [
            'branch_id' => $branchId,
            'customer_id' => $customer['item']['id'] ?? null,
            'valid_until' => $validUntil,
            'notes' => $notes !== '' ? $notes : null,
            'items' => $items,
        ];

        $summaryLines = array_values(array_filter([
            $customer['item'] !== null ? 'Pelanggan: ' . $customer['item']['name'] : null,
            $validUntil !== null ? 'Berlaku sampai: ' . $validUntil : null,
            ...$itemSummary,
        ]));

        return $this->draftResult($prefill, $summaryLines, $warnings, $args);
    }

    protected function draftType(): string
    {
        return 'sales_quotation';
    }

    protected function targetRoute(): string
    {
        return '/sales-quotations';
    }

    protected function draftTitle(): string
    {
        return 'Draf penawaran penjualan';
    }
}

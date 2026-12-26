<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Basis bersama draft penjualan (penawaran & pesanan): pelanggan dalam cabang, satu tanggal,
 * catatan, dan baris produk berharga jual. Subclass hanya mendeklarasikan konstanta `SPEC`
 * (metadata tool). Tidak menulis apa pun.
 *
 * @phpstan-type SalesDraftSpec array{
 *     name: string,
 *     permission: string,
 *     tool_description: string,
 *     items_description: string,
 *     date_argument: string,
 *     date_field: string,
 *     date_label: string,
 *     date_description: string,
 *     invalid_date_warning: string,
 *     draft_type: string,
 *     target_route: string,
 *     draft_title: string
 * }
 */
abstract class AbstractSalesDraftTool extends AbstractDraftActionTool
{
    public function name(): string
    {
        return $this->spec()['name'];
    }

    /** @return list<string> */
    public function permissionsAny(): array
    {
        return [$this->spec()['permission']];
    }

    public function description(): string
    {
        return $this->spec()['tool_description'] . ' Does not save anything. Customers and products are matched within the user\'s branch. '
            . 'Call this tool even when some details are missing; do not refuse to call just to ask clarifying questions in chat unless required arguments cannot be formed. '
            . 'Missing or non-exact fields are returned as form warnings.';
    }

    public function inputSchema(): array
    {
        $spec = $this->spec();

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'customer_query' => ['type' => 'string', 'description' => 'Customer name in the user\'s branch (max 100 chars).'],
                $spec['date_argument'] => ['type' => 'string', 'description' => $spec['date_description']],
                'notes' => ['type' => 'string', 'description' => 'Notes for the user to review (max 1000 chars).'],
                'items' => [
                    'type' => 'array',
                    'maxItems' => self::MAX_ITEMS,
                    'description' => $spec['items_description'],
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

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->effectiveBranch($user);
        $warnings = [];

        $customer = $this->matchCustomer($args['customer_query'] ?? null, $branchId, $user);
        $this->addMatchWarning($warnings, $customer['status'], $args['customer_query'] ?? null, 'Pelanggan', 'Pilih pelanggan di formulir.', $customer['candidates']);

        $spec = $this->spec();
        $dateArgument = $spec['date_argument'];
        $date = $this->sanitizeDate($args[$dateArgument] ?? null);

        if (($args[$dateArgument] ?? null) !== null && $date === null) {
            $warnings[] = $spec['invalid_date_warning'];
        }

        $notes = ToolInvocationResult::truncateUntrustedText($args['notes'] ?? null, self::NOTES_MAX);

        [$items, $itemSummary] = $this->resolveProductItems($args, $branchId, $warnings, withUnitPrice: true, user: $user);

        $prefill = [
            'branch_id' => $branchId,
            'customer_id' => $customer['item']['id'] ?? null,
            $spec['date_field'] => $date,
            'notes' => $notes !== '' ? $notes : null,
            'items' => $items,
        ];

        $summaryLines = array_values(array_filter([
            $customer['item'] !== null
                ? 'Pelanggan: ' . $customer['item']['name']
                : ($customer['status'] === 'partial' ? 'Pelanggan belum dipilih; kandidat terdekat ' . $this->formatCandidateNames($customer['candidates']) : null),
            $date !== null ? $spec['date_label'] . ': ' . $date : null,
            ...$itemSummary,
        ]));

        return $this->draftResult($prefill, $summaryLines, $warnings, $args);
    }

    protected function draftType(): string
    {
        return $this->spec()['draft_type'];
    }

    protected function targetRoute(): string
    {
        return $this->spec()['target_route'];
    }

    protected function draftTitle(): string
    {
        return $this->spec()['draft_title'];
    }

    /**
     * Metadata tool. Subclass mengembalikan literal array tunggal (lihat SalesDraftSpec).
     *
     * @return SalesDraftSpec
     */
    abstract protected function spec(): array;
}

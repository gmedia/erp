<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Draft permintaan pembelian (prefill `/purchase-requests`). Hanya membaca produk dan
 * departemen; tidak menulis apa pun. Produk tidak ditemukan/ambigu menjadi peringatan.
 */
final class DraftPurchaseRequestTool extends AbstractDraftActionTool
{
    private const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    public function name(): string
    {
        return 'draft_purchase_request';
    }

    public function description(): string
    {
        return 'Prepare a purchase request DRAFT (items, department, required date, priority) for the user to review and submit in the form. '
            . 'Does not save anything. Products are matched within the user\'s branch. '
            . 'Call this tool even when some details are missing; do not refuse to call just to ask clarifying questions in chat unless required arguments cannot be formed. '
            . 'Missing or non-exact fields are returned as form warnings.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'department_query' => ['type' => 'string', 'description' => 'Department name (max 100 chars).'],
                'required_date' => ['type' => 'string', 'description' => 'Date the goods are needed, format Y-m-d.'],
                'priority' => ['type' => 'string', 'enum' => self::PRIORITIES, 'description' => 'Priority: low, normal, high, or urgent.'],
                'notes' => ['type' => 'string', 'description' => 'Notes for the user to review (max 1000 chars).'],
                'items' => [
                    'type' => 'array',
                    'maxItems' => self::MAX_ITEMS,
                    'description' => 'Items to request (max 20).',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'product_query' => ['type' => 'string', 'description' => 'Product code or name.'],
                            'quantity' => ['type' => 'number', 'description' => 'Positive quantity.'],
                            'notes' => ['type' => 'string', 'description' => 'Item notes.'],
                        ],
                        'required' => ['product_query', 'quantity'],
                    ],
                ],
            ],
        ];
    }

    public function permissionsAny(): array
    {
        return ['purchase_request.create'];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->effectiveBranch($user);
        $warnings = [];

        $department = $this->matchDepartment($args['department_query'] ?? null);
        $this->addMatchWarning($warnings, $department['status'], $args['department_query'] ?? null, 'Departemen', 'Pilih departemen di formulir.', $department['candidates']);

        $requiredDate = $this->sanitizeDate($args['required_date'] ?? null);

        if (($args['required_date'] ?? null) !== null && $requiredDate === null) {
            $warnings[] = 'Tanggal dibutuhkan tidak valid (format Y-m-d). Isi di formulir.';
        }

        $priority = in_array($args['priority'] ?? null, self::PRIORITIES, true) ? (string) $args['priority'] : 'normal';
        $notes = ToolInvocationResult::truncateUntrustedText($args['notes'] ?? null, self::NOTES_MAX);

        [$items, $itemSummary] = $this->resolveProductItems($args, $branchId, $warnings, withUnitPrice: false, user: $user);

        $prefill = [
            'branch_id' => $branchId,
            'department_id' => $department['item']['id'] ?? null,
            'required_date' => $requiredDate,
            'priority' => $priority,
            'notes' => $notes !== '' ? $notes : null,
            'items' => $items,
        ];

        $summaryLines = array_values(array_filter([
            $department['item'] !== null
                ? 'Departemen: ' . $department['item']['name']
                : ($department['status'] === 'partial' ? 'Departemen belum dipilih; kandidat terdekat ' . $this->formatCandidateNames($department['candidates']) : null),
            $requiredDate !== null ? 'Dibutuhkan: ' . $requiredDate : null,
            'Prioritas: ' . $priority,
            ...$itemSummary,
        ]));

        return $this->draftResult($prefill, $summaryLines, $warnings, $args);
    }

    protected function draftType(): string
    {
        return 'purchase_request';
    }

    protected function targetRoute(): string
    {
        return '/purchase-requests';
    }

    protected function draftTitle(): string
    {
        return 'Draf permintaan pembelian';
    }
}

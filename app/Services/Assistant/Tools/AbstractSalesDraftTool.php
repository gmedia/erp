<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Basis bersama draft penjualan (penawaran & pesanan): pelanggan dalam cabang, satu tanggal,
 * catatan, dan baris produk berharga jual. Subclass hanya mendeklarasikan skema tanggal,
 * permission, dan rute. Tidak menulis apa pun.
 */
abstract class AbstractSalesDraftTool extends AbstractDraftActionTool
{
    public function description(): string
    {
        return $this->toolDescription() . ' Does not save anything. Customers and products are matched within the user\'s branch.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'customer_query' => ['type' => 'string', 'description' => 'Customer name in the user\'s branch (max 100 chars).'],
                $this->dateArgument() => ['type' => 'string', 'description' => $this->dateDescription()],
                'notes' => ['type' => 'string', 'description' => 'Notes for the user to review (max 1000 chars).'],
                'items' => [
                    'type' => 'array',
                    'maxItems' => self::MAX_ITEMS,
                    'description' => $this->itemsDescription(),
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

        $customer = $this->matchCustomer($args['customer_query'] ?? null, $branchId);
        $this->addMatchWarning($warnings, $customer['status'], $args['customer_query'] ?? null, 'Pelanggan', 'Pilih pelanggan di formulir.');

        $date = $this->sanitizeDate($args[$this->dateArgument()] ?? null);

        if (($args[$this->dateArgument()] ?? null) !== null && $date === null) {
            $warnings[] = $this->invalidDateWarning();
        }

        $notes = ToolInvocationResult::truncateUntrustedText($args['notes'] ?? null, self::NOTES_MAX);

        [$items, $itemSummary] = $this->resolveProductItems($args, $branchId, $warnings, withUnitPrice: true);

        $prefill = [
            'branch_id' => $branchId,
            'customer_id' => $customer['item']['id'] ?? null,
            $this->dateField() => $date,
            'notes' => $notes !== '' ? $notes : null,
            'items' => $items,
        ];

        $summaryLines = array_values(array_filter([
            $customer['item'] !== null ? 'Pelanggan: ' . $customer['item']['name'] : null,
            $date !== null ? $this->dateLabel() . ': ' . $date : null,
            ...$itemSummary,
        ]));

        return $this->draftResult($prefill, $summaryLines, $warnings, $args);
    }

    /** Nama field tanggal di input (mis. `delivery_date`). */
    abstract protected function dateArgument(): string;

    /** Kunci tanggal di prefill (mis. `expected_delivery_date`). */
    abstract protected function dateField(): string;

    /** Label tanggal di ringkasan (mis. `Pengiriman`). */
    abstract protected function dateLabel(): string;

    /** Deskripsi tanggal untuk skema tool (mis. `Expected delivery date, format Y-m-d.`). */
    abstract protected function dateDescription(): string;

    /** Pesan peringatan bila tanggal diisi tapi tidak sah. */
    abstract protected function invalidDateWarning(): string;

    /** Deskripsi tool (kalimat bahasa Inggris untuk model). */
    abstract protected function toolDescription(): string;

    /** Deskripsi daftar item untuk skema tool. */
    abstract protected function itemsDescription(): string;
}

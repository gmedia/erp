<?php

namespace App\Actions\Manufacturing\Concerns;

use App\Models\SubcontractOrder;
use Illuminate\Validation\ValidationException;

/**
 * Sinkronisasi item pesanan subkontrak (T6B-PR5, #1343), dipakai Create & Update.
 *
 * Item selalu diganti utuh saat payload `items` dikirim. Kuantitas dihitung/diperiksa dengan BCMath dan
 * baris dikunci dalam urutan `product_id` agar deterministik.
 */
trait SyncsSubcontractOrderItems
{
    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function normalizeItems(array $items): array
    {
        $normalized = array_map(function (array $item): array {
            $sent = $this->decimal($item['quantity_sent'] ?? null);
            $returned = $this->decimal($item['quantity_returned'] ?? null);
            $scrap = $this->decimal($item['quantity_scrap'] ?? null);

            if (bccomp(bcadd($returned, $scrap, 4), $sent, 4) > 0) {
                throw ValidationException::withMessages([
                    'items' => [__('validation.manufacturing.subcontract_quantity_exceeds_sent')],
                ])->status(422);
            }

            return [
                'product_id' => (int) $item['product_id'],
                'quantity_sent' => $sent,
                'quantity_returned' => $returned,
                'quantity_scrap' => $scrap,
                'unit_cost' => $this->decimal($item['unit_cost'] ?? null),
                'notes' => $item['notes'] ?? null,
            ];
        }, $items);

        usort($normalized, static fn (array $a, array $b): int => $a['product_id'] <=> $b['product_id']);

        return $normalized;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    protected function replaceItems(SubcontractOrder $order, array $items): void
    {
        // Kunci baris lama dalam urutan deterministik sebelum menghapus.
        $order->items()->orderBy('product_id')->lockForUpdate()->pluck('id');
        $order->items()->delete();

        foreach ($items as $item) {
            $order->items()->create($item);
        }
    }

    protected function decimal(mixed $value): string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        return is_int($value) ? (string) $value : '0';
    }
}

<?php

namespace App\Http\Requests\SalesReturns;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Header & baris retur penjualan (T1B-PR8). Dipakai untuk create (draft) dan update (draft).
 *
 * Cek cabang surat jalan dilakukan controller SEBELUM request ini divalidasi, sehingga cross-branch
 * selalu 404 seragam dan tidak pernah 422 (zero cross-branch validation oracle).
 *
 * Anti array injection: nilai skalar (`reason`, `notes`, `items.*.notes`) dan kuantitas wajib
 * string/numeric, bukan array. `items.*.delivery_order_item_id` dibatasi `integer`.
 */
class SaveSalesReturnRequest extends AuthorizedFormRequest
{
    /** Batas kuantitas: kolom sales_return_items.quantity decimal(15,2). */
    private const MAX_QUANTITY = '9999999999999.99';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->rulesFor(partial: false);
    }

    /**
     * Aturan untuk update parsial: header `sometimes`, baris tetap wajib bila array dikirim.
     *
     * @return array<string, mixed>
     */
    public function partialRules(): array
    {
        return $this->rulesFor(partial: true);
    }

    /**
     * @return array<string, mixed>
     */
    private function rulesFor(bool $partial): array
    {
        $header = $partial
            ? [
                'return_date' => ['sometimes', 'required', 'date'],
                'reason' => ['sometimes', 'required', 'string', 'max:255'],
            ]
            : [
                'return_date' => ['required', 'date'],
                'reason' => ['required', 'string', 'max:255'],
            ];

        return [
            ...$header,
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => [$partial ? 'sometimes' : 'required', 'array', 'min:1', 'max:500'],
            'items.*.delivery_order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:' . self::MAX_QUANTITY],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:' . self::MAX_QUANTITY],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}

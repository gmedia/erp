<?php

namespace App\Http\Requests\Manufacturing;

use App\Models\ProductionOrder;
use App\Models\ProductLot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi aksi posting perintah produksi (T4B-PR3b, #1094): issue, complete, reverse.
 *
 * Dipanggil controller SETELAH cakupan cabang diperiksa (anti-oracle). Angka memakai regex ketat tanpa notasi
 * ilmiah, tanggal `date_format:Y-m-d`, dan setiap aturan `exists:` diawali `bail`. Relasi (baris milik order,
 * lot milik produk/cabang) diperiksa di `after()` yang berhenti bila sudah ada galat.
 */
class ProductionOrderActionRequest
{
    private const QUANTITY_REGEX = 'regex:/\A\d{1,11}(\.\d{1,4})?\z/';

    private const MONEY_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function issue(Request $request, ProductionOrder $order): array
    {
        $validator = ValidatorFacade::make($request->all(), [
            'issue_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'items' => ['bail', 'sometimes', 'array', 'max:200'],
            'items.*' => ['bail', 'array'],
            'items.*.id' => ['bail', 'required', 'integer', 'distinct'],
            'items.*.quantity_used' => ['bail', 'sometimes', 'required', 'string', self::QUANTITY_REGEX, 'numeric', 'gte:0'],
            'items.*.product_lot_id' => ['bail', 'sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $validator->after(function (Validator $validator) use ($order): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            self::validateItems($validator, $validator->validated()['items'] ?? [], $order);
        });

        return $validator->validate();
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function complete(Request $request): array
    {
        return ValidatorFacade::make($request->all(), [
            'completion_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'quantity_completed' => ['bail', 'required', 'string', self::QUANTITY_REGEX, 'numeric', 'gt:0'],
            'quantity_scrapped' => ['bail', 'sometimes', 'nullable', 'string', self::QUANTITY_REGEX, 'numeric', 'gte:0'],
            'overhead_cost' => ['bail', 'sometimes', 'nullable', 'string', self::MONEY_REGEX, 'numeric', 'gte:0'],
            'inbound_lot' => ['bail', 'sometimes', 'nullable', 'array'],
            'inbound_lot.lot_number' => ['bail', 'nullable', 'string', 'max:64'],
            'inbound_lot.expiry_date' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'inbound_lot.serial_numbers' => ['bail', 'sometimes', 'array', 'max:1000'],
            'inbound_lot.serial_numbers.*' => ['bail', 'required', 'string', 'max:128', 'distinct'],
        ])->validate();
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function reverse(Request $request): array
    {
        return ValidatorFacade::make($request->all(), [
            'reversal_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'reason' => ['bail', 'required', 'string', 'max:500'],
        ])->validate();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private static function validateItems(Validator $validator, array $items, ProductionOrder $order): void
    {
        $order->loadMissing('items');
        $byId = $order->items->keyBy('id');

        foreach ($items as $index => $override) {
            $item = $byId->get((int) $override['id']);

            if ($item === null) {
                $validator->errors()->add("items.{$index}.id", __('validation.manufacturing.production_order_item_mismatch'));

                continue;
            }

            if (! isset($override['product_lot_id'])) {
                continue;
            }

            // Satu galat seragam untuk lot yang tidak ada / bukan milik produk, gudang efektif, cabang, atau
            // perusahaan order (tanpa oracle `exists:` yang tidak ter-scope; pesan sama untuk semua sebab).
            $lot = ProductLot::query()->find((int) $override['product_lot_id']);
            $effectiveWarehouseId = $item->warehouse_id ?? $order->source_warehouse_id;

            if ($lot === null
                || (int) $lot->product_id !== (int) $item->product_id
                || ($effectiveWarehouseId !== null && (int) $lot->warehouse_id !== (int) $effectiveWarehouseId)
                || ($order->branch_id !== null && (int) $lot->branch_id !== (int) $order->branch_id)
                || ($order->company_id !== null && $lot->company_id !== null && (int) $lot->company_id !== (int) $order->company_id)) {
                $validator->errors()->add("items.{$index}.product_lot_id", __('validation.manufacturing.production_order_lot_product_mismatch'));
            }
        }
    }
}

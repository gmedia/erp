<?php

namespace App\Http\Requests\Manufacturing;

use App\Models\SubcontractOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;

/**
 * Validasi penerimaan barang jadi subkontrak (T6B-PR6, #1344).
 *
 * Bentuk angka dicek dengan regex desimal (tanpa notasi ilmiah/float). Cakupan produk, lot, gudang,
 * bin, kepemilikan baris order, status, dan sisa kuantitas diperiksa Action di bawah kunci baris
 * agar respons 422 seragam dan bebas oracle.
 */
class ReceiveSubcontractFinishedGoodsRequest
{
    private const DECIMAL_18_4_REGEX = 'regex:/\A\d{1,14}(\.\d{1,4})?\z/';

    private const DECIMAL_18_2_REGEX = 'regex:/\A\d{1,16}(\.\d{1,2})?\z/';

    private const DECIMAL_15_2_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(Request $request, SubcontractOrder $order): array
    {
        $validator = ValidatorFacade::make($request->all(), self::rules());
        $data = $validator->validate();

        $data['received_at'] = isset($data['received_at'])
            ? Carbon::parse((string) $data['received_at'])->toDateString()
            : now()->toDateString();

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'warehouse_id' => ['bail', 'required', 'integer', 'min:1'],
            'warehouse_bin_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'received_at' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'conversion_cost' => ['bail', 'required', 'string', self::DECIMAL_18_2_REGEX, 'numeric', 'gte:0'],
            'status' => ['bail', 'prohibited'],
            'company_id' => ['bail', 'prohibited'],
            'branch_id' => ['bail', 'prohibited'],
            'subcontract_order_id' => ['bail', 'prohibited'],
            'items' => ['bail', 'required', 'array', 'min:1', 'max:200'],
            'items.*' => ['bail', 'array'],
            'items.*.subcontract_order_item_id' => ['bail', 'required', 'integer', 'min:1'],
            'items.*.product_id' => ['bail', 'required', 'integer', 'min:1'],
            'items.*.product_lot_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'items.*.received_qty' => ['bail', 'required', 'string', self::DECIMAL_18_4_REGEX, 'numeric', 'gte:0'],
            'items.*.scrap_qty' => ['bail', 'nullable', 'string', self::DECIMAL_18_4_REGEX, 'numeric', 'gte:0'],
            'items.*.unit_cost' => ['bail', 'required', 'string', self::DECIMAL_15_2_REGEX, 'numeric', 'gte:0'],
        ];
    }
}

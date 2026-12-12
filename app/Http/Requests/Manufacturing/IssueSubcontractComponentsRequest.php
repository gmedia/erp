<?php

namespace App\Http\Requests\Manufacturing;

use App\Models\SubcontractOrder;
use App\Services\Manufacturing\SubcontractComponentScopeValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi pengeluaran komponen ke subkontraktor (T6B-PR5, #1343).
 *
 * Bentuk angka dicek dengan regex decimal(18,4) (tanpa notasi ilmiah). Cakupan produk/lot/gudang/bin
 * diperiksa oleh {@see SubcontractComponentScopeValidator} dengan pesan 422 seragam.
 */
class IssueSubcontractComponentsRequest
{
    private const DECIMAL_18_4_REGEX = 'regex:/\A\d{1,14}(\.\d{1,4})?\z/';

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(Request $request, SubcontractOrder $order): array
    {
        $validator = ValidatorFacade::make($request->all(), self::rules());

        $validator->after(function (Validator $validator) use ($order): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var array<int, array<string, mixed>> $components */
            $components = $validator->validated()['components'] ?? [];
            app(SubcontractComponentScopeValidator::class)->validate($order, $components);
        });

        $data = $validator->validate();
        $data['issued_at'] = isset($data['issued_at'])
            ? Carbon::parse((string) $data['issued_at'])->toDateString()
            : now()->toDateString();

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'issued_at' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'components' => ['bail', 'required', 'array', 'min:1', 'max:200'],
            'components.*' => ['bail', 'array'],
            'components.*.product_id' => ['bail', 'required', 'integer', 'min:1'],
            'components.*.warehouse_id' => ['bail', 'required', 'integer', 'min:1'],
            'components.*.warehouse_bin_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'components.*.product_lot_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'components.*.quantity' => ['bail', 'required', 'string', self::DECIMAL_18_4_REGEX, 'numeric', 'gt:0'],
            'components.*.unit_cost' => ['bail', 'sometimes', 'nullable', 'string', self::DECIMAL_18_4_REGEX, 'numeric', 'gte:0'],
            'components.*.notes' => ['bail', 'nullable', 'string', 'max:255'],
        ];
    }
}

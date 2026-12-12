<?php

namespace App\Http\Requests\Manufacturing;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\BillOfMaterial;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\SubcontractOrder;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi pesanan subkontrak draft (T6B-PR5, #1343), dipakai POST dan PUT.
 *
 * Dipanggil controller SETELAH cakupan cabang diperiksa. Relasi lintas tabel divalidasi dengan query
 * bercakupan perusahaan (bukan `exists:` tanpa scope) sehingga id tenant lain menjadi 422 seragam tanpa
 * membocorkan keberadaannya. Status tidak pernah diterima dari CRUD; transisi hanya lewat endpoint aksi.
 */
class SaveSubcontractOrderRequest
{
    /**
     * decimal(18,4): maksimal 14 digit integer + 4 desimal, tanpa notasi ilmiah.
     */
    private const DECIMAL_18_4_REGEX = 'regex:/\A\d{1,14}(\.\d{1,4})?\z/';

    /**
     * @return array<string, mixed> data tervalidasi
     *
     * @throws ValidationException
     */
    public static function validate(Request $request, ?SubcontractOrder $current = null, ?int $branchId = null, ?int $companyId = null): array
    {
        $validator = ValidatorFacade::make($request->all(), self::rulesFor($current));

        $validator->after(function (Validator $validator) use ($request, $current, $branchId, $companyId): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            self::validateRelations($validator, $validator->validated(), $request, $current, $branchId, $companyId);
        });

        return $validator->validate();
    }

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(?SubcontractOrder $current = null): array
    {
        $create = $current === null;

        return [
            'status' => ['prohibited'],
            'company_id' => ['prohibited'],
            'order_number' => ['bail', 'sometimes', 'nullable', 'string', 'max:40'],
            'supplier_id' => $create
                ? ['bail', 'required', 'integer', 'min:1']
                : ['bail', 'sometimes', 'required', 'integer', 'min:1'],
            'branch_id' => $create ? ['bail', 'nullable', 'integer', 'min:1'] : ['prohibited'],
            'bill_of_material_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'production_order_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'due_date' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['bail', 'nullable', 'string', 'max:2000'],
            'items' => ['bail', 'sometimes', 'array', 'min:1', 'max:200'],
            'items.*' => ['bail', 'array'],
            'items.*.product_id' => ['bail', 'required', 'integer', 'min:1'],
            'items.*.quantity_sent' => ['bail', 'required', 'string', self::DECIMAL_18_4_REGEX, 'numeric', 'gt:0'],
            'items.*.quantity_returned' => ['bail', 'sometimes', 'nullable', 'string', self::DECIMAL_18_4_REGEX, 'numeric', 'gte:0'],
            'items.*.quantity_scrap' => ['bail', 'sometimes', 'nullable', 'string', self::DECIMAL_18_4_REGEX, 'numeric', 'gte:0'],
            'items.*.unit_cost' => ['bail', 'sometimes', 'nullable', 'string', self::DECIMAL_18_4_REGEX, 'numeric', 'gte:0'],
            'items.*.notes' => ['bail', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function validateRelations(
        Validator $validator,
        array $data,
        Request $request,
        ?SubcontractOrder $current,
        ?int $branchId,
        ?int $companyId,
    ): void {
        if ($companyId === null) {
            $companyId = $current !== null
                ? (int) $current->company_id
                : app(CompanyScopeResolver::class)->resolve($request);
        }

        if ($branchId === null && $current !== null) {
            $branchId = $current->branch_id;
        }

        self::validateOrderNumber($validator, $data, $current, $companyId);

        if (array_key_exists('supplier_id', $data) && $data['supplier_id'] !== null) {
            self::validateSupplier($validator, (int) $data['supplier_id'], $companyId);
        }

        if (array_key_exists('bill_of_material_id', $data) && $data['bill_of_material_id'] !== null) {
            self::validateBillOfMaterial($validator, (int) $data['bill_of_material_id'], $companyId);
        }

        if (array_key_exists('production_order_id', $data) && $data['production_order_id'] !== null) {
            self::validateProductionOrder($validator, (int) $data['production_order_id'], $companyId, $branchId);
        }

        if (isset($data['items']) && is_array($data['items'])) {
            self::validateItems($validator, $data['items'], $companyId);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function validateOrderNumber(Validator $validator, array $data, ?SubcontractOrder $current, ?int $companyId): void
    {
        $number = $data['order_number'] ?? null;

        if (! is_string($number) || $number === '' || $companyId === null) {
            return;
        }

        $exists = SubcontractOrder::query()
            ->where('company_id', $companyId)
            ->where('order_number', $number)
            ->when($current !== null, fn ($query) => $query->whereKeyNot($current->id))
            ->exists();

        if ($exists) {
            $validator->errors()->add('order_number', __('validation.manufacturing.subcontract_order_number_unique'));
        }
    }

    private static function validateSupplier(Validator $validator, int $supplierId, ?int $companyId): void
    {
        $supplier = Supplier::query()->with('branch:id,company_id')->find($supplierId);

        if ($supplier === null) {
            $validator->errors()->add('supplier_id', __('validation.manufacturing.subcontract_supplier_invalid'));

            return;
        }

        if ($companyId !== null) {
            $supplierCompanyId = self::branchCompanyId($supplier->branch_id);

            if ($supplierCompanyId !== null && $supplierCompanyId !== $companyId) {
                $validator->errors()->add('supplier_id', __('validation.manufacturing.subcontract_supplier_invalid'));
            }
        }
    }

    private static function validateBillOfMaterial(Validator $validator, int $billOfMaterialId, ?int $companyId): void
    {
        $bom = BillOfMaterial::query()
            ->with('finishedProduct.branch:id,company_id')
            ->find($billOfMaterialId);

        if ($bom === null) {
            $validator->errors()->add('bill_of_material_id', __('validation.manufacturing.subcontract_bom_invalid'));

            return;
        }

        if ($companyId !== null) {
            $bomCompanyId = self::productCompanyId($bom->finishedProduct);

            if ($bomCompanyId !== null && $bomCompanyId !== $companyId) {
                $validator->errors()->add('bill_of_material_id', __('validation.manufacturing.subcontract_bom_invalid'));
            }
        }
    }

    private static function validateProductionOrder(Validator $validator, int $productionOrderId, ?int $companyId, ?int $branchId): void
    {
        $order = ProductionOrder::query()->find($productionOrderId);

        if ($order === null) {
            $validator->errors()->add('production_order_id', __('validation.manufacturing.subcontract_production_order_invalid'));

            return;
        }

        $orderCompanyId = $order->company_id !== null
            ? (int) $order->company_id
            : self::branchCompanyId($order->branch_id);

        if ($companyId !== null && $orderCompanyId !== null && $orderCompanyId !== $companyId) {
            $validator->errors()->add('production_order_id', __('validation.manufacturing.subcontract_production_order_invalid'));

            return;
        }

        if ($branchId !== null && $order->branch_id !== null && (int) $order->branch_id !== $branchId) {
            $validator->errors()->add('production_order_id', __('validation.manufacturing.subcontract_production_order_invalid'));
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private static function validateItems(Validator $validator, array $items, ?int $companyId): void
    {
        $seen = [];

        foreach ($items as $index => $item) {
            $productId = (int) ($item['product_id'] ?? 0);

            if (isset($seen[$productId])) {
                $validator->errors()->add("items.{$index}.product_id", __('validation.manufacturing.subcontract_duplicate_product'));

                continue;
            }

            $seen[$productId] = true;
            self::validateProduct($validator, "items.{$index}.product_id", $productId, $companyId);
            self::validateItemQuantities($validator, $index, $item);
        }
    }

    private static function validateProduct(Validator $validator, string $field, int $productId, ?int $companyId): void
    {
        $product = Product::query()->with('branch:id,company_id')->find($productId);

        if ($product === null || $product->type === 'service') {
            $validator->errors()->add($field, __('validation.manufacturing.subcontract_product_invalid'));

            return;
        }

        if ($companyId === null) {
            return;
        }

        $productCompanyId = self::productCompanyId($product);

        if ($productCompanyId !== null && $productCompanyId !== $companyId) {
            $validator->errors()->add($field, __('validation.manufacturing.subcontract_product_invalid'));
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function validateItemQuantities(Validator $validator, int|string $index, array $item): void
    {
        $sent = self::decimal($item['quantity_sent'] ?? null);
        $returned = self::decimal($item['quantity_returned'] ?? null);
        $scrap = self::decimal($item['quantity_scrap'] ?? null);

        if (bccomp(bcadd($returned, $scrap, 4), $sent, 4) > 0) {
            $validator->errors()->add("items.{$index}.quantity_returned", __('validation.manufacturing.subcontract_quantity_exceeds_sent'));
        }
    }

    private static function productCompanyId(?Product $product): ?int
    {
        if ($product === null || $product->branch_id === null) {
            return null;
        }

        return self::branchCompanyId($product->branch_id);
    }

    private static function branchCompanyId(?int $branchId): ?int
    {
        if ($branchId === null) {
            return null;
        }

        $companyId = Branch::query()->whereKey($branchId)->value('company_id');

        return $companyId !== null
            ? (int) $companyId
            : app(CompanyScopeResolver::class)->defaultCompanyId();
    }

    private static function decimal(mixed $value): string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        return is_int($value) ? (string) $value : '0';
    }
}

<?php

namespace App\Http\Requests\SalesOrders;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Aturan header, baris, dan milestone pesanan penjualan (T1B-PR6). Mata uang dikunci IDR.
 *
 * Cakupan cabang diperiksa di authorize() (sebelum validasi rules()): payload yang memindahkan
 * SO ke cabang lain untuk user ber-scope mendapat 403, tanpa membocorkan detail validasi.
 */
class StoreSalesOrderRequest extends AuthorizedFormRequest
{
    use HasSupportedCurrencyRules;
    use ResolvesBranchScope;

    /** @var list<string> */
    public const ITEM_TYPES = [
        SalesOrderItem::ITEM_TYPE_STOCKABLE,
        SalesOrderItem::ITEM_TYPE_SERVICE,
        SalesOrderItem::ITEM_TYPE_NON_STOCK,
    ];

    /** @var list<string> */
    public const BILLING_MODES = [
        SalesOrder::BILLING_MODE_STANDARD,
        SalesOrder::BILLING_MODE_MILESTONE,
    ];

    /**
     * Urutan: (1) record rute di luar cabang -> 404 (tanpa oracle), (2) payload ke cabang lain -> 403.
     */
    public function authorize(): bool
    {
        $allowed = $this->resolveBranchScope(null);

        if ($allowed === null) {
            return true;
        }

        $route = $this->route('sales_order');

        if ($route instanceof SalesOrder && $route->branch_id !== $allowed) {
            abort(404);
        }

        $requested = $this->input('branch_id');
        $requestedBranchId = is_numeric($requested) ? (int) $requested : null;

        return $requestedBranchId === null || $requestedBranchId === $allowed;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'order_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:64',
                Rule::unique('sales_orders', 'order_number'),
            ],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'company_id' => ['sometimes', 'nullable', 'integer', 'exists:companies,id'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'sales_quotation_id' => ['sometimes', 'nullable', 'integer', 'exists:sales_quotations,id'],
            'default_warehouse_id' => ['sometimes', 'nullable', 'integer', 'exists:warehouses,id'],
            'order_date' => ['required', 'date'],
            'expected_delivery_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:order_date'],
            'billing_mode' => ['sometimes', 'string', 'in:' . implode(',', self::BILLING_MODES)],
            'currency' => ['sometimes', ...$this->supportedCurrencyRules(), 'in:IDR'],
            'payment_terms' => ['sometimes', 'nullable', 'string', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.item_type' => ['required', 'string', 'in:' . implode(',', self::ITEM_TYPES)],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'items.*.description' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:500'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.discount_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_group_id' => ['sometimes', 'nullable', 'integer', 'exists:tax_groups,id'],
            'items.*.tax_rule_id' => ['sometimes', 'nullable', 'integer', 'exists:tax_rules,id'],
            'items.*.sort_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'items.*.price_source' => ['sometimes', 'nullable', 'string', 'in:price_list,catalog_default,manual_override'],
            'items.*.is_tax_inclusive' => ['sometimes', 'boolean'],

            'milestones' => ['sometimes', 'nullable', 'array'],
            'milestones.*.sequence' => ['sometimes', 'integer', 'min:1'],
            'milestones.*.name' => ['required', 'string', 'max:150'],
            'milestones.*.percentage' => ['required', 'numeric', 'gt:0', 'max:100'],
            'milestones.*.amount' => ['required', 'numeric', 'min:0'],
            'milestones.*.due_condition' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Mode milestone wajib membawa jadwal; mode standar mengabaikan `milestones`.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('billing_mode') === SalesOrder::BILLING_MODE_MILESTONE
                && empty($this->input('milestones'))) {
                $validator->errors()->add('milestones', __('sales_orders.milestones_required'));
            }
        });
    }
}

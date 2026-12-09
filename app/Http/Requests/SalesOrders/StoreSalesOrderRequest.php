<?php

namespace App\Http\Requests\SalesOrders;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotation;
use App\Models\Warehouse;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Aturan header, baris, dan milestone pesanan penjualan (T1B-PR6). Mata uang dikunci IDR.
 *
 * Cakupan cabang diperiksa di authorize() (sebelum validasi rules()): payload yang memindahkan
 * SO ke cabang lain untuk user ber-scope mendapat 403, tanpa membocorkan detail validasi.
 *
 * Angka: `decimal:0,2` + `max` mencegah notasi ilmiah (`1e5`) yang akan memicu ValueError PHP 8 (500).
 * Milestone hanya divalidasi saat billing_mode = milestone (efektif, termasuk nilai tersimpan pada PUT).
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

    private const MAX_AMOUNT = '999999999999.99';

    /**
     * Urutan: (1) record rute di luar cabang -> 404 (tanpa oracle), (2) payload ke cabang lain -> 403.
     */
    public function authorize(): bool
    {
        // Batas perusahaan berlaku untuk SEMUA user (termasuk view_all_branches tanpa view_all_companies),
        // diperiksa SEBELUM validasi `exists` agar tidak menjadi oracle lintas perusahaan (#1181).
        $this->assertPayloadReferencesInActiveCompany();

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
            'customer_id' => ['bail', 'required', StrictPositiveInt::rule(), 'exists:customers,id'],
            'branch_id' => ['bail', 'required', StrictPositiveInt::rule(), 'exists:branches,id'],
            'company_id' => ['bail', 'sometimes', 'nullable', StrictPositiveInt::rule(), 'exists:companies,id'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'sales_quotation_id' => ['bail', 'sometimes', 'nullable', StrictPositiveInt::rule(), 'exists:sales_quotations,id'],
            'default_warehouse_id' => ['bail', 'sometimes', 'nullable', StrictPositiveInt::rule(), 'exists:warehouses,id'],
            'order_date' => ['required', 'date'],
            'expected_delivery_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:order_date'],
            'billing_mode' => ['sometimes', 'string', 'in:' . implode(',', self::BILLING_MODES)],
            'currency' => ['sometimes', ...$this->supportedCurrencyRules(), 'in:IDR'],
            'payment_terms' => ['sometimes', 'nullable', 'string', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.item_type' => ['required', 'string', 'in:' . implode(',', self::ITEM_TYPES)],
            'items.*.product_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:products,id'],
            'items.*.warehouse_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:warehouses,id'],
            'items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'items.*.description' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:500'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:' . self::MAX_AMOUNT],
            'items.*.unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:' . self::MAX_AMOUNT],
            'items.*.discount_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'items.*.tax_group_id' => ['sometimes', 'nullable', 'integer', 'exists:tax_groups,id'],
            'items.*.tax_rule_id' => ['sometimes', 'nullable', 'integer', 'exists:tax_rules,id'],
            'items.*.sort_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'items.*.price_source' => ['sometimes', 'nullable', 'string', 'in:price_list,catalog_default,manual_override'],
            'items.*.is_tax_inclusive' => ['sometimes', 'boolean'],

            ...$this->milestoneRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'milestones.required' => __('sales_orders.milestones_required'),
            'milestones.min' => __('sales_orders.milestones_required'),
        ];
    }

    /**
     * Kepemilikan customer & penawaran dicek terhadap cabang yang diizinkan (cegah probe lintas cabang).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->assertRecordsInAllowedBranch($validator);
        });
    }

    /**
     * Customer, penawaran, produk baris, gudang default, dan gudang baris milik perusahaan lain -> 403 `company.scope_forbidden`.
     * Baris tanpa `company_id` (legacy) dianggap milik perusahaan default; id yang tidak ada dibiarkan
     * ke aturan `exists`.
     */
    private function assertPayloadReferencesInActiveCompany(): void
    {
        $resolver = app(CompanyScopeResolver::class);
        $activeCompanyId = $resolver->resolve($this);

        if ($activeCompanyId === null) {
            return;
        }

        $defaultCompanyId = $resolver->defaultCompanyId();
        $foreign = static fn (mixed $companyId): bool => ($companyId !== null ? (int) $companyId : $defaultCompanyId) !== $activeCompanyId;

        $customerId = $this->positiveId($this->input('customer_id'));
        if ($customerId !== null) {
            $customer = Customer::query()->whereKey($customerId)->first(['id', 'company_id']);
            $this->denyIf($customer !== null && $foreign($customer->company_id));
        }

        $quotationId = $this->positiveId($this->input('sales_quotation_id'));
        if ($quotationId !== null) {
            $quotation = SalesQuotation::query()->whereKey($quotationId)->first(['id', 'company_id']);
            $this->denyIf($quotation !== null && $foreign($quotation->company_id));
        }

        $warehouseIds = [$this->positiveId($this->input('default_warehouse_id'))];
        $productIds = [];
        $items = $this->input('items');

        foreach (is_array($items) ? $items : [] as $item) {
            $warehouseIds[] = is_array($item) ? $this->positiveId($item['warehouse_id'] ?? null) : null;
            $productIds[] = is_array($item) ? $this->positiveId($item['product_id'] ?? null) : null;
        }

        $productIds = array_values(array_unique(array_filter($productIds)));

        if ($productIds !== []) {
            foreach (Product::query()->whereIn('id', $productIds)->get(['id', 'company_id']) as $product) {
                $this->denyIf($foreign($product->company_id));
            }
        }

        $warehouseIds = array_values(array_unique(array_filter($warehouseIds)));

        if ($warehouseIds === []) {
            return;
        }

        $warehouses = Warehouse::query()->with('branch:id,company_id')->whereIn('id', $warehouseIds)->get(['id', 'branch_id', 'company_id']);

        foreach ($warehouses as $warehouse) {
            $this->denyIf($foreign($warehouse->company_id ?? $warehouse->branch?->company_id));
        }
    }

    private function denyIf(bool $condition): void
    {
        if ($condition) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }

    /**
     * Defense-in-depth: bentuk yang bisa dipaksa DB (`"+2"`, `2.0`, `true`) tetap dipetakan ke id agar
     * rujukan lintas perusahaan ditolak 403 sebelum validasi.
     */
    private function positiveId(mixed $value): ?int
    {
        return StrictPositiveInt::coerce($value);
    }

    /**
     * Aturan termin hanya berlaku bila billing_mode efektif = milestone. Mode standar mengabaikan
     * `milestones` sepenuhnya (tidak ada validasi, tidak disimpan).
     *
     * @return array<string, mixed>
     */
    private function milestoneRules(): array
    {
        if ($this->effectiveBillingMode() !== SalesOrder::BILLING_MODE_MILESTONE) {
            return [];
        }

        return [
            'milestones' => ['required', 'array', 'min:1'],
            'milestones.*.sequence' => ['sometimes', 'integer', 'min:1'],
            'milestones.*.name' => ['required', 'string', 'max:150'],
            'milestones.*.percentage' => ['required', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
            'milestones.*.amount' => ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:' . self::MAX_AMOUNT],
            'milestones.*.due_condition' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Billing mode efektif: nilai request, atau nilai tersimpan pada PUT, atau standard.
     */
    private function effectiveBillingMode(): string
    {
        $stored = $this->route('sales_order');
        $fallback = $stored instanceof SalesOrder ? (string) $stored->billing_mode : SalesOrder::BILLING_MODE_STANDARD;

        return (string) $this->input('billing_mode', $fallback);
    }

    /**
     * Customer dan penawaran asal harus berada dalam cabang yang diizinkan user (scope), bila user ber-scope.
     */
    private function assertRecordsInAllowedBranch(Validator $validator): void
    {
        $allowed = $this->resolveBranchScope(null);

        if ($allowed === null) {
            return;
        }

        $customerId = $this->input('customer_id');

        if (is_numeric($customerId)
            && Customer::query()->whereKey((int) $customerId)->where('branch_id', '!=', $allowed)->exists()) {
            $validator->errors()->add('customer_id', __('sales_orders.customer_outside_branch'));
        }

        $quotationId = $this->input('sales_quotation_id');

        if (is_numeric($quotationId)
            && SalesQuotation::query()->whereKey((int) $quotationId)->where('branch_id', '!=', $allowed)->exists()) {
            $validator->errors()->add('sales_quotation_id', __('sales_orders.quotation_outside_branch'));
        }
    }
}

<?php

namespace App\Http\Requests\Products;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\ValidatesCustomFields;
use App\Models\Product;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

abstract class AbstractProductRequest extends AuthorizedFormRequest
{
    use HasSometimesArrayRules;
    use ValidatesCustomFields;

    public function rules(): array
    {
        return [
            'code' => $this->withSometimes(['required', 'string', 'max:255', $this->codeUniqueRule()]),
            'name' => $this->withSometimes(['required', 'string', 'max:255']),
            'description' => $this->withSometimes(['nullable', 'string']),
            'type' => $this->withSometimes([
                'required',
                'in:raw_material,work_in_progress,finished_good,purchased_good,service',
            ]),
            'product_category_id' => $this->withSometimes(['required', $this->companyVisibleExistsRule('product_categories')]),
            'unit_id' => $this->withSometimes(['required', $this->companyVisibleExistsRule('units')]),
            'unit_conversions' => ['sometimes', 'array', 'max:20'],
            'unit_conversions.*.unit_id' => [
                'required',
                'integer',
                'distinct',
                $this->companyVisibleExistsRule('units'),
                $this->notStockUnitRule(),
            ],
            'unit_conversions.*.factor' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999'],
            'branch_id' => $this->withSometimes(['nullable', 'exists:branches,id']),
            'cost' => $this->withSometimes(['required', 'numeric', 'min:0']),
            'selling_price' => $this->withSometimes(['required', 'numeric', 'min:0']),
            'billing_model' => $this->withSometimes(['required', 'in:one_time,subscription,both']),
            'status' => $this->withSometimes(['required', 'in:active,inactive,discontinued']),
            'notes' => $this->withSometimes(['nullable', 'string']),
            ...$this->customFieldRules(),
        ];
    }

    protected function customFieldEntity(): string
    {
        return 'products';
    }

    abstract protected function usesSometimes(): bool;

    /**
     * Satuan stok produk selalu berisi 1, jadi tidak boleh didaftarkan lagi sebagai satuan tambahan.
     */
    private function notStockUnitRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $product = $this->route('product');
            $stockUnitId = $this->input('unit_id') ?? ($product instanceof Product ? $product->unit_id : null);

            if ($stockUnitId !== null && (int) $value === (int) $stockUnitId) {
                $fail(__('products.unit_conversion_is_stock_unit'));
            }
        };
    }

    /**
     * Kode cukup unik di dalam satu perusahaan (#1947). Produk bersama (tanpa `company_id`) dipakai semua perusahaan:
     * kodenya tidak boleh sama dengan produk mana pun, dan tidak boleh dipakai lagi oleh produk perusahaan.
     */
    private function codeUniqueRule(): Unique
    {
        $product = $this->route('product');
        $rule = Rule::unique('products', 'code')->ignore($product);
        $companyId = $this->activeCompanyId();

        if ($companyId === null || ($product instanceof Product && $product->company_id === null)) {
            return $rule;
        }

        return $rule->where(fn (Builder $query) => Product::limitToCodeScope($query, $companyId));
    }

    /**
     * Kategori/satuan milik perusahaan lain ditolak 422; baris global (`company_id` null) tetap boleh.
     */
    private function companyVisibleExistsRule(string $table): Exists
    {
        $rule = Rule::exists($table, 'id');
        $companyId = $this->activeCompanyId();

        if ($companyId === null) {
            return $rule;
        }

        return $rule->where(fn (Builder $query) => $query
            ->whereNull('company_id')
            ->orWhere('company_id', $companyId));
    }

    private function activeCompanyId(): ?int
    {
        return app(CompanyScopeResolver::class)->resolve($this);
    }
}

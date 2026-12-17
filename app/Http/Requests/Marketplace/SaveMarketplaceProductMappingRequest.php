<?php

namespace App\Http\Requests\Marketplace;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Marketplace\Concerns\AssertsMarketplaceScope;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\Product;
use App\Support\Validation\StrictPositiveInt;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi bersama create/update pemetaan produk marketplace (T6C-MKT-PR3, #1462).
 *
 * `external_product_id` unik per koneksi; produk harus berasal dari perusahaan koneksi.
 */
abstract class SaveMarketplaceProductMappingRequest extends AuthorizedFormRequest
{
    use AssertsMarketplaceScope;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $connection = $this->route('connection');
        $connectionId = $connection instanceof MarketplaceConnection ? (int) $connection->getKey() : 0;
        $mapping = $this->mapping();
        $presence = $this->isCreate() ? ['required'] : ['sometimes', 'required'];

        $externalUnique = Rule::unique('marketplace_product_mappings', 'external_product_id')
            ->where(fn ($query) => $query->where('marketplace_connection_id', $connectionId));

        if ($mapping !== null) {
            $externalUnique->ignore((int) $mapping->getKey());
        }

        return [
            'product_id' => [
                ...($this->isCreate() ? ['required'] : ['sometimes', 'required']),
                'bail',
                StrictPositiveInt::rule(),
                'exists:products,id',
            ],
            'external_product_id' => [...$presence, 'string', 'max:255', $externalUnique],
            'external_sku' => ['sometimes', 'nullable', 'string', 'max:255'],
            'safety_buffer_qty' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $connection = $this->route('connection');
                $mapping = $this->mapping();

                if (! $connection instanceof MarketplaceConnection) {
                    return;
                }

                $productId = $this->has('product_id')
                    ? $this->input('product_id')
                    : $mapping?->product_id;

                if (! is_int($productId) && ! (is_string($productId) && ctype_digit($productId))) {
                    return;
                }

                $product = Product::query()->find((int) $productId);

                if ($product === null) {
                    return;
                }

                $companies = app(CompanyScopeResolver::class);
                $connectionCompanyId = $companies->normalizeCompanyId(
                    $connection->company_id !== null ? (int) $connection->company_id : null,
                );
                $productCompanyId = $companies->normalizeCompanyId(
                    $product->company_id !== null ? (int) $product->company_id : null,
                );

                if (
                    $connectionCompanyId !== null
                    && $productCompanyId !== null
                    && $connectionCompanyId !== $productCompanyId
                ) {
                    $validator->errors()->add('product_id', __('marketplace.product_company_mismatch'));
                }
            },
        ];
    }

    abstract protected function isCreate(): bool;

    protected function prepareForValidation(): void
    {
        $externalProductId = $this->input('external_product_id');

        if (is_string($externalProductId)) {
            $this->merge(['external_product_id' => trim($externalProductId)]);
        }

        $externalSku = $this->input('external_sku');

        if (is_string($externalSku)) {
            $trimmed = trim($externalSku);
            $this->merge(['external_sku' => $trimmed === '' ? null : $trimmed]);
        }

        $this->assertMarketplaceRouteConnectionInScope();
        $this->assertMarketplaceRouteMappingBelongsToConnection();
    }

    private function mapping(): ?MarketplaceProductMapping
    {
        $mapping = $this->route('mapping');

        return $mapping instanceof MarketplaceProductMapping ? $mapping : null;
    }
}

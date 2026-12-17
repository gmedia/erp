<?php

namespace App\Http\Requests\Marketplace;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Marketplace\Concerns\AssertsMarketplaceScope;
use App\Models\MarketplaceConnection;
use App\Support\Validation\StrictPositiveInt;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Validasi bersama store & update koneksi marketplace (T6C-MKT-PR3, #1462).
 *
 * Kredensial dan `webhook_secret` bersifat write-only: diterima sebagai input,
 * tidak pernah dikembalikan resource. Nama koneksi unik per perusahaan + provider.
 */
class SaveMarketplaceConnectionRequest extends AuthorizedFormRequest
{
    use AssertsMarketplaceScope;

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(
        bool $isCreate,
        int $companyId,
        ?int $ignoreConnectionId = null,
        ?string $provider = null,
    ): array {
        $presence = $isCreate ? ['required'] : ['sometimes', 'required'];

        return [
            'provider' => [...$presence, 'string', Rule::in(MarketplaceConnection::PROVIDERS)],
            'name' => [
                ...$presence,
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail) use ($companyId, $ignoreConnectionId, $provider): void {
                    if (! is_string($value) || $provider === null || $provider === '') {
                        return;
                    }

                    $query = MarketplaceConnection::query()
                        ->where('company_id', $companyId)
                        ->where('provider', $provider)
                        ->where('name', trim($value));

                    if ($ignoreConnectionId !== null) {
                        $query->whereKeyNot($ignoreConnectionId);
                    }

                    if ($query->exists()) {
                        $fail(__('marketplace.connection_name_unique'));
                    }
                },
            ],
            'branch_id' => $isCreate
                ? ['nullable', 'bail', StrictPositiveInt::rule(), 'exists:branches,id']
                : ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:branches,id'],
            'credentials' => ['sometimes', 'nullable', 'array'],
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'config' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'safety_buffer_qty' => ['sometimes', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $connection = $this->route('connection');
        $ignoreConnectionId = $connection instanceof MarketplaceConnection ? (int) $connection->getKey() : null;
        $companyId = app(CompanyScopeResolver::class)->resolve($this) ?? 0;
        $provider = $this->input('provider');

        if (! is_string($provider) || $provider === '') {
            $provider = $connection instanceof MarketplaceConnection ? $connection->provider : null;
        }

        return self::rulesFor($this->isMethod('POST'), $companyId, $ignoreConnectionId, $provider);
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            $this->merge(['name' => trim($name)]);
        }

        $this->assertMarketplaceRouteConnectionInScope();
        $this->assertMarketplacePayloadBranchInScope();
    }
}

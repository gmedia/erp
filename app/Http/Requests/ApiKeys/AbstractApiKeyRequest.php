<?php

namespace App\Http\Requests\ApiKeys;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\ApiKey;
use App\Models\Branch;
use App\Support\ApiKeys\ApiKeyScopes;
use App\Support\ApiKeys\FieldAllowlistFilter;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

/**
 * Aturan bersama Store/Update API key (T4E-PR1, #1088).
 *
 * - Scope eksplisit dari daftar putih; wildcard `*` ditolak 422.
 * - `allowed_fields` per resource wajib subset dari daftar field non-PII resource itu.
 * - `allowed_ips` hanya IP/CIDR valid (IPv4/IPv6).
 * - `bail` sebelum aturan DB; callback `after()` selalu berhenti bila sudah ada galat dan
 *   jatuh ke atribut `$current` pada PUT parsial.
 */
abstract class AbstractApiKeyRequest extends AuthorizedFormRequest
{
    private const MAX_IPS = 50;

    public static function isValidIpOrCidr(string $entry): bool
    {
        if (! str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        [$address, $mask] = explode('/', $entry, 2);

        if (preg_match('/\A\d{1,3}\z/', $mask) !== 1) {
            return false;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return (int) $mask <= 32;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return (int) $mask <= 128;
        }

        return false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $current = $this->currentApiKey();
        $partial = $current !== null ? ['sometimes'] : [];
        $maxRate = max(1, (int) config('api_keys.max_rate_limit_per_minute', 600));

        return [
            'name' => [...$partial, 'bail', 'required', 'string', 'max:120'],
            'branch_id' => ['nullable', 'bail', $this->plainIdRule(), 'integer', 'exists:branches,id'],
            'scopes' => [...$partial, 'bail', 'required', 'array', 'min:1', 'max:' . count(ApiKeyScopes::ALLOWED)],
            'scopes.*' => ['bail', 'string', $this->scopeRule()],
            'allowed_fields' => ['nullable', 'bail', 'array'],
            'allowed_fields.*' => ['nullable', 'bail', 'array'],
            'allowed_ips' => ['nullable', 'bail', 'array', 'max:' . self::MAX_IPS],
            'allowed_ips.*' => ['bail', 'string', 'max:50', $this->ipRule()],
            'rate_limit_per_minute' => ['sometimes', 'bail', 'required', $this->plainIdRule(), 'integer', 'min:1', 'max:' . $maxRate],
            'expires_at' => ['nullable', 'bail', 'string', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $current = $this->currentApiKey();

            $this->validateBranch($validator);
            $this->validateAllowedFields($validator, $current);
            $this->validateExpiry($validator, $current);
        });
    }

    protected function currentApiKey(): ?ApiKey
    {
        $apiKey = $this->route('apiKey');

        return $apiKey instanceof ApiKey ? $apiKey : null;
    }

    private function validateBranch(Validator $validator): void
    {
        if (! $this->filled('branch_id')) {
            return;
        }

        $companyId = app(CompanyScopeResolver::class)->resolve($this);
        $belongs = $companyId !== null
            && Branch::query()->whereKey((int) $this->input('branch_id'))->where('company_id', $companyId)->exists();

        if (! $belongs) {
            $validator->errors()->add('branch_id', __('api_key.branch_not_in_company'));
        }
    }

    private function validateAllowedFields(Validator $validator, ?ApiKey $current): void
    {
        if (! $this->has('allowed_fields') || ! is_array($this->input('allowed_fields'))) {
            return;
        }

        /** @var list<string> $scopes */
        $scopes = $this->has('scopes') ? $this->input('scopes') : ($current === null ? [] : $current->scopes);

        foreach ($this->input('allowed_fields') as $resource => $fields) {
            $error = $this->allowedFieldsError($scopes, $resource, $fields);

            if ($error !== null) {
                $validator->errors()->add('allowed_fields', $error);

                return;
            }
        }
    }

    /**
     * @param  list<string>  $scopes
     */
    private function allowedFieldsError(array $scopes, mixed $resource, mixed $fields): ?string
    {
        if (! is_string($resource) || ! array_key_exists($resource, FieldAllowlistFilter::SAFE_FIELDS)) {
            return __('api_key.field_resource_unknown', ['resource' => is_string($resource) ? $resource : '?']);
        }

        if (! in_array(ApiKeyScopes::RESOURCE_SCOPES[$resource], $scopes, true)) {
            return __('api_key.field_resource_scope_missing', [
                'resource' => $resource,
                'scope' => ApiKeyScopes::RESOURCE_SCOPES[$resource],
            ]);
        }

        // Fail-closed: hanya null / [] yang berarti baseline default; tipe lain (string/int/bool) ditolak.
        if ($fields === null || $fields === []) {
            return null;
        }

        if (! is_array($fields)) {
            return __('api_key.field_not_allowed', ['field' => '?', 'resource' => $resource]);
        }

        foreach ($fields as $field) {
            if (! is_string($field) || ! in_array($field, FieldAllowlistFilter::SAFE_FIELDS[$resource], true)) {
                return __('api_key.field_not_allowed', [
                    'field' => is_string($field) ? $field : '?',
                    'resource' => $resource,
                ]);
            }
        }

        return null;
    }

    private function validateExpiry(Validator $validator, ?ApiKey $current): void
    {
        if ($current !== null || ! $this->filled('expires_at')) {
            return;
        }

        if (strtotime((string) $this->input('expires_at')) <= time()) {
            $validator->errors()->add('expires_at', __('api_key.expires_in_past'));
        }
    }

    private function scopeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            if (ApiKeyScopes::isWildcard($value)) {
                $fail(__('api_key.wildcard_scope_not_allowed'));

                return;
            }

            if (! in_array($value, ApiKeyScopes::ALLOWED, true)) {
                $fail(__('api_key.scope_not_allowed', ['scope' => $value]));
            }
        };
    }

    private function ipRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! self::isValidIpOrCidr($value)) {
                $fail(__('api_key.invalid_ip_entry', ['value' => is_string($value) ? $value : '?']));
            }
        };
    }

    private function plainIdRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            // Hanya integer positif murni atau string digit bulat positif: tolak bool, float,
            // notasi ilmiah (1e2 / "1e2" / 100.0), array, nol, dan negatif.
            $valid = (is_int($value) && $value > 0)
                || (is_string($value) && preg_match('/\A[1-9]\d*\z/', $value) === 1);

            if (! $valid) {
                $fail(__('company.invalid_id', ['attribute' => $attribute]));
            }
        };
    }
}

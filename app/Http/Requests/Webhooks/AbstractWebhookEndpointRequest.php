<?php

namespace App\Http\Requests\Webhooks;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Branch;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookUrlValidator;
use App\Support\Webhooks\WebhookEvents;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

/**
 * Aturan bersama Store/Update endpoint webhook (T4E-PR2, #1091).
 *
 * - `events` eksplisit dari daftar putih; wildcard `*` dan event tak dikenal ditolak 422.
 * - URL divalidasi guard SSRF (`WebhookUrlValidator`) di `after()`; galatnya dilempar sebagai
 *   `ApiErrorException` 422 (`error_code` = `webhook.url_*`).
 * - `bail` sebelum aturan DB; `after()` berhenti bila sudah ada galat dan jatuh ke atribut `$current` pada PUT parsial.
 */
abstract class AbstractWebhookEndpointRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $partial = $this->currentEndpoint() !== null ? ['sometimes'] : [];

        return [
            'name' => [...$partial, 'bail', 'required', 'string', 'max:120'],
            'url' => [...$partial, 'bail', 'required', 'string', 'max:' . WebhookUrlValidator::MAX_URL_LENGTH],
            'events' => [...$partial, 'bail', 'required', 'array', 'min:1', 'max:' . count(WebhookEvents::ALLOWED)],
            'events.*' => ['bail', 'string', 'distinct', $this->eventRule()],
            'branch_id' => ['nullable', 'bail', $this->plainIdRule(), 'integer', 'exists:branches,id'],
            'is_active' => ['sometimes', 'bail', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateBranch($validator);

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $current = $this->currentEndpoint();
            $url = $this->has('url') ? $this->input('url') : $current?->url;

            if (is_string($url) && ($current === null || $this->has('url'))) {
                app(WebhookUrlValidator::class)->validate($url);
            }
        });
    }

    protected function currentEndpoint(): ?WebhookEndpoint
    {
        $endpoint = $this->route('webhookEndpoint');

        return $endpoint instanceof WebhookEndpoint ? $endpoint : null;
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
            $validator->errors()->add('branch_id', __('webhook.branch_not_in_company'));
        }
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

    private function eventRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            if (WebhookEvents::isWildcard($value)) {
                $fail(__('webhook.wildcard_event_not_allowed'));

                return;
            }

            if (! WebhookEvents::isAllowed($value)) {
                $fail(__('webhook.event_not_allowed', ['event' => $value]));
            }
        };
    }
}

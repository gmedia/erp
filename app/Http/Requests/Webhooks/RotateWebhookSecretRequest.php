<?php

namespace App\Http\Requests\Webhooks;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\WebhookEndpoint;
use App\Support\Webhooks\WebhookEndpointAccess;
use Closure;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Rotasi secret: `grace_hours` opsional (0 = secret lama langsung tidak berlaku; default `webhooks.rotation_grace_hours`).
 */
class RotateWebhookSecretRequest extends AuthorizedFormRequest
{
    public const MAX_GRACE_HOURS = 720;

    public function authorize(): bool
    {
        $endpoint = $this->route('webhookEndpoint');

        if (! $endpoint instanceof WebhookEndpoint || ! WebhookEndpointAccess::inScope($this, $endpoint)) {
            throw new NotFoundHttpException;
        }

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'grace_hours' => [
                'nullable',
                'bail',
                // Tolak float JSON (`1e2` -> 100.0) dan bool: hanya int atau string digit 1-3 karakter.
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_int($value) && ! (is_string($value) && preg_match('/\A\d{1,3}\z/', $value) === 1)) {
                        $fail(__('company.invalid_id', ['attribute' => $attribute]));
                    }
                },
                'integer',
                'min:0',
                'max:' . self::MAX_GRACE_HOURS,
            ],
        ];
    }
}

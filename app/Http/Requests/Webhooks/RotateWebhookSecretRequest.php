<?php

namespace App\Http\Requests\Webhooks;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\WebhookEndpoint;
use App\Support\Webhooks\WebhookEndpointAccess;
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

        if ($endpoint instanceof WebhookEndpoint && ! WebhookEndpointAccess::inScope($this, $endpoint)) {
            throw new NotFoundHttpException;
        }

        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'grace_hours' => ['nullable', 'bail', 'regex:/\A\d{1,3}\z/', 'integer', 'min:0', 'max:' . self::MAX_GRACE_HOURS],
        ];
    }
}

<?php

namespace App\Http\Requests\Webhooks;

use App\Models\WebhookEndpoint;
use App\Support\Webhooks\WebhookEndpointAccess;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cakupan perusahaan/cabang dicek di `authorize()` (sebelum validasi) agar PUT lintas
 * perusahaan/cabang selalu 404 seragam dan tidak menjadi oracle 422.
 */
class UpdateWebhookEndpointRequest extends AbstractWebhookEndpointRequest
{
    public function authorize(): bool
    {
        $endpoint = $this->currentEndpoint();

        if (! $endpoint instanceof WebhookEndpoint || ! WebhookEndpointAccess::inScope($this, $endpoint)) {
            throw new NotFoundHttpException;
        }

        return true;
    }
}

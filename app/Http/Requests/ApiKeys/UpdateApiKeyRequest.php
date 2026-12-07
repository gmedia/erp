<?php

namespace App\Http\Requests\ApiKeys;

use App\Models\ApiKey;
use App\Support\ApiKeys\ApiKeyAccess;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cakupan perusahaan/cabang dicek di `authorize()` (sebelum validasi) agar PUT lintas
 * perusahaan/cabang selalu 404 seragam dan tidak menjadi oracle 422.
 */
class UpdateApiKeyRequest extends AbstractApiKeyRequest
{
    public function authorize(): bool
    {
        $apiKey = $this->currentApiKey();

        if ($apiKey instanceof ApiKey && ! ApiKeyAccess::inScope($this, $apiKey)) {
            throw new NotFoundHttpException;
        }

        return true;
    }
}

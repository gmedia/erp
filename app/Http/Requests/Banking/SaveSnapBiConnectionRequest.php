<?php

namespace App\Http\Requests\Banking;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SnapBiConnection;
use App\Services\Banking\SnapBi\SnapBiSignatureService;
use App\Services\Webhooks\WebhookUrlValidator;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi buat/ubah koneksi SNAP BI (T7B2-PR2, #1621).
 *
 * `base_url` wajib lolos guard SSRF {@see WebhookUrlValidator}; kunci privat RSA
 * wajib valid dan minimal 2048 bit. Rahasia hanya diterima sebagai input tulis dan
 * tidak pernah dikembalikan pada respons.
 */
class SaveSnapBiConnectionRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isUpdate = $this->route('connection') instanceof SnapBiConnection;

        return [
            'branch_id' => ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:branches,id'],
            'bank_account_id' => [
                $isUpdate ? 'sometimes' : 'required',
                'bail',
                StrictPositiveInt::rule(),
                'exists:accounts,id',
            ],
            'name' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:120'],
            'provider_code' => ['sometimes', 'nullable', 'string', 'max:60'],
            'environment' => ['sometimes', 'string', Rule::in(SnapBiConnection::ENVIRONMENTS)],
            'base_url' => [
                $isUpdate ? 'sometimes' : 'required',
                'string',
                'max:' . WebhookUrlValidator::MAX_URL_LENGTH,
            ],
            'token_path' => ['sometimes', 'string', 'min:1', 'max:255'],
            'balance_inquiry_path' => ['sometimes', 'string', 'min:1', 'max:255'],
            'bank_statement_path' => ['sometimes', 'string', 'min:1', 'max:255'],
            'account_no' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:64'],
            'partner_id' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:64'],
            'channel_id' => ['sometimes', 'string', 'max:32'],
            'client_id' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:128'],
            'client_secret' => $isUpdate
                ? ['sometimes', 'nullable', 'string', 'max:4096']
                : ['required', 'string', 'max:4096'],
            'private_key_pem' => $isUpdate
                ? ['sometimes', 'nullable', 'string', 'max:20000']
                : ['required', 'string', 'max:20000'],
            'bank_public_key_pem' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'inbound_signature_mode' => [
                'sometimes',
                'string',
                Rule::in(SnapBiConnection::INBOUND_SIGNATURE_MODES),
            ],
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'allowed_webhook_cidrs' => ['sometimes', 'nullable', 'array'],
            'allowed_webhook_cidrs.*' => ['string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $baseUrl = $this->input('base_url');

                if (is_string($baseUrl) && trim($baseUrl) !== '') {
                    app(WebhookUrlValidator::class)->validate(trim($baseUrl));
                }

                $privateKey = $this->input('private_key_pem');

                if (is_string($privateKey) && trim($privateKey) !== '') {
                    app(SnapBiSignatureService::class)->assertValidPrivateKey($privateKey);
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $merges = [];

        foreach (['name', 'base_url', 'account_no', 'partner_id', 'client_id'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $merges[$field] = trim($value);
            }
        }

        if (isset($merges['base_url'])) {
            $merges['base_url'] = rtrim($merges['base_url'], '/');
        }

        foreach (['token_path', 'balance_inquiry_path', 'bank_statement_path'] as $field) {
            $value = $this->input($field);

            if (is_string($value) && trim($value) !== '') {
                $merges[$field] = '/' . ltrim(trim($value), '/');
            }
        }

        if ($merges !== []) {
            $this->merge($merges);
        }
    }
}

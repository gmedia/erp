<?php

namespace App\Http\Requests\Crm;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\OmnichannelChannel;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validasi bersama store & update kanal omnichannel (T6C-CRM-PR3, #1454).
 *
 * Kredensial bersifat write-only: diterima sebagai array, tidak pernah divalidasi
 * sebagai output. Nama kanal unik per perusahaan aktif. Kanal aktif wajib memiliki
 * rahasia webhook (WhatsApp: app_secret; Email: webhook_secret atau verify_token)
 * dan override base_url per kanal ditolak (#1489).
 */
class SaveOmnichannelChannelRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate, int $companyId, ?int $ignoreChannelId = null): array
    {
        $presence = $isCreate ? ['required'] : ['sometimes', 'required'];

        $nameRule = Rule::unique('omnichannel_channels', 'name')
            ->where(fn ($query) => $query->where('company_id', $companyId));

        if ($ignoreChannelId !== null) {
            $nameRule->ignore($ignoreChannelId);
        }

        return [
            'name' => [...$presence, 'string', 'max:255', $nameRule],
            'channel_type' => [...$presence, 'string', Rule::in(OmnichannelChannel::TYPES)],
            'branch_id' => $isCreate
                ? ['nullable', 'integer', 'exists:branches,id']
                : ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'credentials' => ['sometimes', 'nullable', 'array'],
            'config' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Pastikan kanal aktif memiliki konfigurasi rahasia webhook yang valid.
     * Memperhitungkan merge credentials dan penggantian config seperti controller.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function assertActiveWebhookConfiguration(array $validated, ?OmnichannelChannel $existing = null): void
    {
        foreach (['credentials', 'config'] as $prefix) {
            $incoming = $validated[$prefix] ?? null;

            if (! is_array($incoming)) {
                continue;
            }

            if (array_key_exists('base_url', $incoming)) {
                throw ValidationException::withMessages([
                    "{$prefix}.base_url" => [__('omnichannel.base_url_not_allowed')],
                ]);
            }

            foreach (['app_secret', 'webhook_secret', 'verify_token'] as $field) {
                if (! array_key_exists($field, $incoming) || $incoming[$field] === null) {
                    continue;
                }

                $value = $incoming[$field];

                if (! is_string($value) || strlen(trim($value)) < 8 || strlen($value) > 2000) {
                    $message = $field === 'app_secret'
                        ? __('omnichannel.app_secret_required')
                        : __('omnichannel.webhook_secret_required');

                    throw ValidationException::withMessages([
                        "{$prefix}.{$field}" => [$message],
                    ]);
                }
            }
        }

        $channelType = (string) ($validated['channel_type'] ?? $existing->channel_type ?? '');
        $isActive = array_key_exists('is_active', $validated)
            ? (bool) $validated['is_active']
            : ($existing->is_active ?? true);

        if (! $isActive) {
            return;
        }

        $credentials = $existing !== null && is_array($existing->credentials) ? $existing->credentials : [];

        if (array_key_exists('credentials', $validated)) {
            $incoming = $validated['credentials'];
            $credentials = is_array($incoming) ? array_replace($credentials, $incoming) : [];
        }

        $config = $existing !== null && is_array($existing->config) ? $existing->config : [];

        if (array_key_exists('config', $validated)) {
            $config = is_array($validated['config']) ? $validated['config'] : [];
        }

        $read = static function (string $key) use ($credentials, $config): ?string {
            foreach ([$credentials[$key] ?? null, $config[$key] ?? null] as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    return trim($candidate);
                }
            }

            return null;
        };

        if ($channelType === OmnichannelChannel::TYPE_WHATSAPP) {
            $secret = $read('app_secret');

            if ($secret === null || strlen($secret) < 8) {
                $message = __('omnichannel.app_secret_required');

                throw ValidationException::withMessages([
                    'credentials.app_secret' => [$message],
                    'config.app_secret' => [$message],
                ]);
            }

            return;
        }

        if ($channelType === OmnichannelChannel::TYPE_EMAIL) {
            $secret = $read('webhook_secret');
            $token = $read('verify_token');

            if (($secret === null || strlen($secret) < 8) && ($token === null || strlen($token) < 8)) {
                $message = __('omnichannel.webhook_secret_required');

                throw ValidationException::withMessages([
                    'credentials.webhook_secret' => [$message],
                    'config.webhook_secret' => [$message],
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $channel = $this->route('channel');
        $ignoreChannelId = $channel instanceof OmnichannelChannel ? (int) $channel->getKey() : null;
        $companyId = app(CompanyScopeResolver::class)->resolve($this) ?? 0;

        return self::rulesFor($this->isMethod('POST'), $companyId, $ignoreChannelId);
    }
}

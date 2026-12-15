<?php

namespace App\Http\Resources\Crm;

use App\Models\OmnichannelChannel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kanal omnichannel (T6C-CRM-PR3, #1454).
 *
 * Kredensial tidak pernah diekspos: hanya boolean `has_credentials`. Nilai config
 * yang tampak sensitif (secret/token/password) juga disaring.
 *
 * @property OmnichannelChannel $resource
 *
 * @mixin OmnichannelChannel
 */
class OmnichannelChannelResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $channel = $this->resource;
        $credentials = is_array($channel->credentials) ? $channel->credentials : [];

        return [
            'id' => $channel->id,
            'ulid' => $channel->ulid,
            'company_id' => $channel->company_id,
            'branch_id' => $channel->branch_id,
            'name' => $channel->name,
            'channel_type' => $channel->channel_type,
            'config' => $this->sanitizeConfig($channel->config),
            'has_credentials' => $credentials !== [],
            'is_active' => (bool) $channel->is_active,
            'company' => $channel->company?->only(['id', 'name']),
            'branch' => $channel->branch?->only(['id', 'name']),
            'created_at' => $channel->created_at?->toIso8601String(),
            'updated_at' => $channel->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sanitizeConfig(mixed $config): ?array
    {
        if (! is_array($config)) {
            return null;
        }

        return $this->sanitizeArray($config);
    }

    /**
     * @param  array<string|int, mixed>  $values
     * @return array<string|int, mixed>
     */
    private function sanitizeArray(array $values): array
    {
        $sanitized = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                continue;
            }

            $sanitized[$key] = is_array($value) ? $this->sanitizeArray($value) : $value;
        }

        return $sanitized;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        return str_contains($normalized, 'secret')
            || str_contains($normalized, 'token')
            || str_contains($normalized, 'password')
            || str_contains($normalized, 'credential')
            || $normalized === 'key'
            || str_ends_with($normalized, '_key');
    }
}

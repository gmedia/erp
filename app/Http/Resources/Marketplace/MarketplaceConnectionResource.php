<?php

namespace App\Http\Resources\Marketplace;

use App\Models\MarketplaceConnection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Koneksi marketplace (T6C-MKT-PR3, #1462).
 *
 * Kredensial dan `webhook_secret` tidak pernah diekspos: hanya boolean
 * `has_credentials` / `has_webhook_secret`. Nilai config yang tampak sensitif disaring.
 *
 * @property MarketplaceConnection $resource
 *
 * @mixin MarketplaceConnection
 */
class MarketplaceConnectionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $connection = $this->resource;
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];
        $webhookSecret = $connection->webhook_secret;
        $safetyBuffer = $connection->getAttribute('safety_buffer_qty');

        return [
            'id' => $connection->id,
            'ulid' => $connection->ulid,
            'company_id' => $connection->company_id,
            'branch_id' => $connection->branch_id,
            'provider' => $connection->provider,
            'name' => $connection->name,
            'config' => $this->sanitizeConfig($connection->config),
            'has_credentials' => $credentials !== [],
            'has_webhook_secret' => is_string($webhookSecret) && trim($webhookSecret) !== '',
            'is_active' => (bool) $connection->is_active,
            'safety_buffer_qty' => $safetyBuffer !== null ? (string) $safetyBuffer : '0.0000',
            'last_synced_at' => $connection->last_synced_at?->toIso8601String(),
            'product_mappings_count' => $connection->product_mappings_count,
            'sync_logs_count' => $connection->sync_logs_count,
            'company' => $connection->company?->only(['id', 'name']),
            'branch' => $connection->branch?->only(['id', 'name']),
            'created_at' => $connection->created_at?->toIso8601String(),
            'updated_at' => $connection->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sanitizeConfig(mixed $config): ?array
    {
        return is_array($config) ? $this->filterSensitiveEntries($config) : null;
    }

    /**
     * @param  array<string|int, mixed>  $values
     * @return array<string|int, mixed>
     */
    private function filterSensitiveEntries(array $values): array
    {
        $result = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && $this->isSensitiveConfigKey($key)) {
                continue;
            }

            $result[$key] = is_array($value)
                ? $this->filterSensitiveEntries($value)
                : $value;
        }

        return $result;
    }

    private function isSensitiveConfigKey(string $key): bool
    {
        $normalized = strtolower($key);
        $fragments = ['secret', 'token', 'password', 'credential'];

        foreach ($fragments as $fragment) {
            if (str_contains($normalized, $fragment)) {
                return true;
            }
        }

        return $normalized === 'key' || str_ends_with($normalized, '_key');
    }
}

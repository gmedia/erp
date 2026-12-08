<?php

namespace App\Http\Resources\ApiKeys;

use App\Models\ApiKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Representasi API key untuk admin. TIDAK PERNAH memuat plaintext maupun `key_hash`;
 * plaintext hanya ditambahkan controller (`plain_text_key`) pada respons create/rotate.
 *
 * @mixin ApiKey
 */
class ApiKeyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'company_id' => $this->company_id,
            'branch_id' => $this->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => $this->branch === null ? null : [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ]),
            'name' => $this->name,
            'key_prefix' => $this->key_prefix,
            'last4' => $this->last4,
            'masked_key' => $this->key_prefix . '_' . str_repeat('*', 8) . $this->last4,
            'scopes' => $this->scopes,
            'allowed_fields' => $this->allowed_fields,
            'allowed_ips' => $this->allowed_ips,
            'rate_limit_per_minute' => $this->rate_limit_per_minute,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'status' => $this->statusLabel(),
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function statusLabel(): string
    {
        return match (true) {
            $this->isRevoked() => 'revoked',
            $this->isExpired() => 'expired',
            default => 'active',
        };
    }
}

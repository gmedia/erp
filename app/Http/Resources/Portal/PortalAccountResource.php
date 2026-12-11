<?php

namespace App\Http\Resources\Portal;

use App\Models\Customer;
use App\Models\PortalAccount;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Representasi akun portal (T5B-PR1, #1292). Selalu memuat `id` numerik + `ulid` (Rule 10);
 * password tidak pernah diekspos.
 *
 * @mixin PortalAccount
 */
class PortalAccountResource extends JsonResource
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
            'company' => $this->whenLoaded('company', fn () => [
                'id' => $this->company->id,
                'name' => $this->company->name,
            ]),
            'portal_type' => $this->portal_type,
            'customer_id' => $this->customer_id,
            'supplier_id' => $this->supplier_id,
            'customer' => $this->whenLoaded('customer', fn () => $this->customer instanceof Customer ? [
                'id' => $this->customer->id,
                'ulid' => $this->customer->ulid,
                'name' => $this->customer->name,
            ] : null),
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier instanceof Supplier ? [
                'id' => $this->supplier->id,
                'ulid' => $this->supplier->ulid,
                'name' => $this->supplier->name,
            ] : null),
            'name' => $this->name,
            'email' => $this->email,
            'is_active' => $this->is_active,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'last_login_ip' => $this->last_login_ip,
            'created_by_user_id' => $this->created_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

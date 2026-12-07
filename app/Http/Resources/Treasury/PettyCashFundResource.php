<?php

namespace App\Http\Resources\Treasury;

use App\Models\PettyCashFund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dana kas kecil (T3B-PR1, #1036). Pemanggil WAJIB eager-load {@see PettyCashFund::RESOURCE_RELATIONS}.
 *
 * @property PettyCashFund $resource
 *
 * @mixin PettyCashFund
 */
class PettyCashFundResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $fund = $this->resource;

        return [
            'id' => $fund->id,
            'ulid' => $fund->ulid,
            'code' => $fund->code,
            'name' => $fund->name,
            'currency' => $fund->currency,
            'imprest_limit' => $fund->imprest_limit,
            'current_balance' => $fund->current_balance,
            'is_active' => (bool) $fund->is_active,
            'branch' => $fund->branch?->only(['id', 'name']),
            'gl_account' => $fund->glAccount?->only(['id', 'code', 'name']),
            'custodian' => $fund->custodian?->only(['id', 'name']),
            'created_at' => $fund->created_at?->toIso8601String(),
            'updated_at' => $fund->updated_at?->toIso8601String(),
        ];
    }
}

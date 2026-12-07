<?php

namespace App\Http\Resources\Hr;

use App\Models\Pph21PtkpConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Pph21PtkpConfig $resource
 */
class Pph21PtkpConfigResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'ptkp_code' => $this->resource->ptkp_code,
            'ter_category' => $this->resource->ter_category,
            'annual_ptkp_amount' => $this->resource->annual_ptkp_amount,
            'biaya_jabatan_rate_percent' => $this->resource->biaya_jabatan_rate_percent,
            'biaya_jabatan_monthly_cap' => $this->resource->biaya_jabatan_monthly_cap,
            'biaya_jabatan_annual_cap' => $this->resource->biaya_jabatan_annual_cap,
            'effective_from' => $this->resource->effective_from->toDateString(),
            'effective_to' => $this->resource->effective_to?->toDateString(),
            'is_active' => (bool) $this->resource->is_active,
        ];
    }
}

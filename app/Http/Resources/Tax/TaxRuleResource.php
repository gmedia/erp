<?php

namespace App\Http\Resources\Tax;

use App\Models\TaxRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TaxRule
 */
class TaxRuleResource extends JsonResource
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
            'tax_group_id' => $this->tax_group_id,
            'code' => $this->code,
            'name' => $this->name,
            'tax_type' => $this->tax_type,
            'tax_object_code' => $this->tax_object_code,
            'rate_percent' => $this->rate_percent,
            'dpp_basis_type' => $this->dpp_basis_type,
            'dpp_multiplier' => $this->dpp_multiplier,
            'calculation_formula' => $this->calculation_formula,
            'is_inclusive' => (bool) $this->is_inclusive,
            'is_withholding' => (bool) $this->is_withholding,
            'is_creditable' => (bool) $this->is_creditable,
            'account_id' => $this->account_id,
            'tax_group' => $this->whenLoaded('taxGroup', fn () => [
                'id' => $this->taxGroup->id,
                'ulid' => $this->taxGroup->ulid,
                'code' => $this->taxGroup->code,
                'name' => $this->taxGroup->name,
            ]),
            'account' => $this->whenLoaded('account', fn () => [
                'id' => $this->account->id,
                'code' => $this->account->code,
                'name' => $this->account->name,
            ]),
            'effective_from' => $this->effective_from->toDateString(),
            'effective_to' => $this->effective_to?->toDateString(),
            'is_active' => (bool) $this->is_active,
            'consultant_approved_at' => $this->consultant_approved_at?->toIso8601String(),
            'consultant_approved_by_name' => $this->consultant_approved_by_name,
            'consultant_license_ref' => $this->consultant_license_ref,
            'u6_verification_notes' => $this->u6_verification_notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

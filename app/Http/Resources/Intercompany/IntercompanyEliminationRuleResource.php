<?php

namespace App\Http\Resources\Intercompany;

use App\Models\IntercompanyEliminationRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property IntercompanyEliminationRule $resource
 *
 * @mixin IntercompanyEliminationRule
 */
class IntercompanyEliminationRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rule = $this->resource;

        return [
            'id' => $rule->id,
            'ulid' => $rule->ulid,
            'name' => $rule->name,
            'rule_type' => $rule->rule_type,
            'source_account_code' => $rule->source_account_code,
            'target_account_code' => $rule->target_account_code,
            'is_active' => $rule->is_active,
            'notes' => $rule->notes,
            'created_by' => $rule->created_by,
            'created_at' => $rule->created_at?->toIso8601String(),
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
    }
}

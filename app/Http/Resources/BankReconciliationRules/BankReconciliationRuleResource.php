<?php

namespace App\Http\Resources\BankReconciliationRules;

use App\Models\BankReconciliationRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property BankReconciliationRule $resource
 *
 * @mixin BankReconciliationRule
 */
class BankReconciliationRuleResource extends JsonResource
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
            'company_id' => $rule->company_id,
            'bank_account_id' => $rule->bank_account_id,
            'bank_account' => $this->whenLoaded('bankAccount', fn (): ?array => $rule->bankAccount === null ? null : [
                'id' => $rule->bankAccount->id,
                'code' => $rule->bankAccount->code,
                'name' => $rule->bankAccount->name,
            ]),
            'name' => $rule->name,
            'priority' => $rule->priority,
            'is_active' => $rule->is_active,
            'date_tolerance_days' => $rule->date_tolerance_days,
            'amount_tolerance' => (string) $rule->amount_tolerance,
            'reference_pattern' => $rule->reference_pattern,
            'description_keyword' => $rule->description_keyword,
            'auto_confirm_exact' => $rule->auto_confirm_exact,
            'created_at' => $rule->created_at?->toIso8601String(),
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
    }
}

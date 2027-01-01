<?php

namespace App\Http\Resources\Concerns;

use App\Models\TaxRule;
use Illuminate\Database\Eloquent\Model;

trait BuildsTaxRuleItemResourceData
{
    /**
     * @return array<string, mixed>
     */
    protected function taxRuleItemResourceData(Model $item): array
    {
        $taxRule = $item->relationLoaded('taxRule') ? $item->getRelationValue('taxRule') : null;
        $dppMultiplierSnapshot = $item->getAttribute('dpp_multiplier_snapshot');
        $dppAmount = $item->getAttribute('dpp_amount');
        $taxAmount = $item->getAttribute('tax_amount');

        return [
            'tax_rule_id' => $item->getAttribute('tax_rule_id'),
            'tax_rule' => $taxRule instanceof TaxRule ? [
                'id' => $taxRule->id,
                'code' => $taxRule->code,
                'name' => $taxRule->name,
                'rate_percent' => (string) $taxRule->rate_percent,
                'dpp_multiplier' => (string) $taxRule->dpp_multiplier,
                'tax_type' => $taxRule->tax_type,
                'is_inclusive' => (bool) $taxRule->is_inclusive,
                'is_creditable' => (bool) $taxRule->is_creditable,
            ] : null,
            'dpp_multiplier_snapshot' => $dppMultiplierSnapshot === null ? null : (string) $dppMultiplierSnapshot,
            'dpp_amount' => $dppAmount === null ? null : (string) $dppAmount,
            'tax_amount' => $taxAmount === null ? null : (string) $taxAmount,
        ];
    }
}

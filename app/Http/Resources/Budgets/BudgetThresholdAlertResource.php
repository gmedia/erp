<?php

namespace App\Http\Resources\Budgets;

use App\Models\BudgetThresholdAlert;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property BudgetThresholdAlert $resource
 */
class BudgetThresholdAlertResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $alert = $this->resource;

        return [
            'id' => $alert->id,
            'ulid' => $alert->ulid,
            'company_id' => $alert->company_id,
            'branch_id' => $alert->branch_id,
            'budget_id' => $alert->budget_id,
            'budget' => $alert->relationLoaded('budget') ? [
                'id' => $alert->budget->id,
                'ulid' => $alert->budget->ulid,
                'name' => $alert->budget->name,
                'status' => $alert->budget->status,
            ] : null,
            'budget_line_id' => $alert->budget_line_id,
            'budget_line' => $alert->relationLoaded('budgetLine') && $alert->budgetLine !== null ? [
                'id' => $alert->budgetLine->id,
                'account_id' => $alert->budgetLine->account_id,
                'account_code' => $alert->budgetLine->relationLoaded('account') && $alert->budgetLine->account !== null
                    ? $alert->budgetLine->account->code
                    : null,
                'account_name' => $alert->budgetLine->relationLoaded('account') && $alert->budgetLine->account !== null
                    ? $alert->budgetLine->account->name
                    : null,
                'period_start' => $alert->budgetLine->period_start->format('Y-m-d'),
                'period_end' => $alert->budgetLine->period_end->format('Y-m-d'),
            ] : null,
            'threshold_percent' => $alert->threshold_percent,
            'period_key' => $alert->period_key,
            'budget_amount' => (string) $alert->budget_amount,
            'actual_amount' => (string) $alert->actual_amount,
            'committed_amount' => (string) $alert->committed_amount,
            'utilization_percent' => (string) $alert->utilization_percent,
            'status' => $alert->status,
            'triggered_at' => $alert->triggered_at->toIso8601String(),
            'acknowledged_by' => $alert->relationLoaded('acknowledger') && $alert->acknowledger !== null
                ? ['id' => $alert->acknowledger->id, 'name' => $alert->acknowledger->name]
                : null,
            'acknowledged_at' => $alert->acknowledged_at?->toIso8601String(),
            'created_at' => $alert->created_at?->toIso8601String(),
            'updated_at' => $alert->updated_at?->toIso8601String(),
        ];
    }
}

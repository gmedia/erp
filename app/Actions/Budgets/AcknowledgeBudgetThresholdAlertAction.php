<?php

namespace App\Actions\Budgets;

use App\Exceptions\ApiErrorException;
use App\Models\BudgetThresholdAlert;
use Illuminate\Support\Facades\DB;

/**
 * Mengakui peringatan ambang anggaran (#2357). Hanya peringatan berstatus `open` yang bisa diakui.
 */
class AcknowledgeBudgetThresholdAlertAction
{
    public function execute(BudgetThresholdAlert $alert, int $userId): BudgetThresholdAlert
    {
        return DB::transaction(function () use ($alert, $userId): BudgetThresholdAlert {
            $lockedAlert = BudgetThresholdAlert::query()->whereKey($alert->id)->lockForUpdate()->firstOrFail();

            if ($lockedAlert->status !== BudgetThresholdAlert::STATUS_OPEN) {
                throw ApiErrorException::translated(
                    422,
                    'budget.alert_already_acknowledged',
                    'budget_api.alert_already_acknowledged',
                );
            }

            $lockedAlert->update([
                'status' => BudgetThresholdAlert::STATUS_ACKNOWLEDGED,
                'acknowledged_by' => $userId,
                'acknowledged_at' => now(),
            ]);

            return $lockedAlert->refresh()->load(['budget', 'budgetLine.account', 'acknowledger']);
        });
    }
}

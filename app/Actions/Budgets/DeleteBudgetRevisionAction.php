<?php

namespace App\Actions\Budgets;

use App\Exceptions\ApiErrorException;
use App\Models\BudgetRevision;
use Illuminate\Support\Facades\DB;

/**
 * Menghapus draf revisi anggaran beserta snapshot barisnya (#2357). Revisi yang sudah
 * disetujui/ditolak bersifat permanen untuk jejak audit.
 */
class DeleteBudgetRevisionAction
{
    public function execute(BudgetRevision $revision): void
    {
        DB::transaction(function () use ($revision): void {
            $lockedRevision = BudgetRevision::query()->whereKey($revision->id)->lockForUpdate()->firstOrFail();

            if ($lockedRevision->status !== BudgetRevision::STATUS_DRAFT) {
                throw ApiErrorException::translated(
                    422,
                    'budget.revision_not_draft',
                    'budget_api.revision_not_draft',
                );
            }

            $lockedRevision->delete();
        });
    }
}

<?php

namespace App\Actions\Currency;

use App\Exceptions\ApiErrorException;
use App\Models\FxRevaluation;
use App\Support\Database\TransactionRetrier;

/**
 * Hapus revaluasi hanya saat masih draft (belum ada jurnal). Posted/reversed tidak boleh dihapus.
 */
class DeleteFxRevaluationAction
{
    public function execute(int $revaluationId): void
    {
        TransactionRetrier::run(function () use ($revaluationId): void {
            /** @var FxRevaluation $revaluation */
            $revaluation = FxRevaluation::query()->whereKey($revaluationId)->lockForUpdate()->firstOrFail();

            if ($revaluation->status !== FxRevaluation::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'fx.revaluation_invalid_status', 'fx.revaluation_invalid_status');
            }

            $revaluation->lines()->delete();
            $revaluation->delete();
        });
    }
}

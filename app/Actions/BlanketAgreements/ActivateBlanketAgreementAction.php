<?php

namespace App\Actions\BlanketAgreements;

use App\Exceptions\ApiErrorException;
use App\Models\BlanketPurchaseAgreement;
use App\Support\Database\TransactionRetrier;

class ActivateBlanketAgreementAction
{
    public function execute(BlanketPurchaseAgreement $agreement, ?int $userId): BlanketPurchaseAgreement
    {
        return TransactionRetrier::run(function () use ($agreement, $userId): BlanketPurchaseAgreement {
            $locked = BlanketPurchaseAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== BlanketPurchaseAgreement::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'blanket_agreement.invalid_status', 'blanket_agreement.invalid_status');
            }

            if (! $locked->items()->exists()) {
                throw ApiErrorException::translated(422, 'blanket_agreement.no_items', 'blanket_agreement.no_items');
            }

            if ($locked->end_date->toDateString() < $locked->start_date->toDateString()) {
                throw ApiErrorException::translated(422, 'blanket_agreement.invalid_period', 'blanket_agreement.invalid_period');
            }

            $locked->update([
                'status' => BlanketPurchaseAgreement::STATUS_ACTIVE,
                'activated_at' => now(),
                'updated_by' => $userId,
            ]);

            return $locked;
        }, 'concurrency.conflict');
    }
}

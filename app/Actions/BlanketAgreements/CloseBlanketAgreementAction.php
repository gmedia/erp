<?php

namespace App\Actions\BlanketAgreements;

use App\Exceptions\ApiErrorException;
use App\Models\BlanketPurchaseAgreement;
use App\Support\Database\TransactionRetrier;

class CloseBlanketAgreementAction
{
    public function execute(BlanketPurchaseAgreement $agreement, string $reason, ?int $userId): BlanketPurchaseAgreement
    {
        return TransactionRetrier::run(function () use ($agreement, $reason, $userId): BlanketPurchaseAgreement {
            $locked = BlanketPurchaseAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->firstOrFail();

            $closable = [
                BlanketPurchaseAgreement::STATUS_ACTIVE,
                BlanketPurchaseAgreement::STATUS_EXHAUSTED,
                BlanketPurchaseAgreement::STATUS_EXPIRED,
            ];

            if (! in_array($locked->status, $closable, true)) {
                throw ApiErrorException::translated(422, 'blanket_agreement.invalid_status', 'blanket_agreement.invalid_status');
            }

            $locked->update([
                'status' => BlanketPurchaseAgreement::STATUS_CLOSED,
                'closed_at' => now(),
                'close_reason' => trim($reason),
                'updated_by' => $userId,
            ]);

            return $locked;
        }, 'concurrency.conflict');
    }
}

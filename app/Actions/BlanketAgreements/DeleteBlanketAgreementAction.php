<?php

namespace App\Actions\BlanketAgreements;

use App\Exceptions\ApiErrorException;
use App\Models\BlanketPurchaseAgreement;
use App\Support\Database\TransactionRetrier;

class DeleteBlanketAgreementAction
{
    public function execute(BlanketPurchaseAgreement $agreement): void
    {
        TransactionRetrier::run(function () use ($agreement): void {
            $locked = BlanketPurchaseAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== BlanketPurchaseAgreement::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'blanket_agreement.not_draft', 'blanket_agreement.not_draft');
            }

            $locked->delete();
        }, 'concurrency.conflict');
    }
}

<?php

namespace App\Actions\RecurringDocuments;

use App\Exceptions\ApiErrorException;
use App\Models\RecurringDocument;
use App\Support\Database\TransactionRetrier;

class DeleteRecurringDocumentAction
{
    public function execute(RecurringDocument $document): void
    {
        TransactionRetrier::run(function () use ($document): void {
            /** @var RecurringDocument $locked */
            $locked = RecurringDocument::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->runs()->exists()) {
                throw ApiErrorException::translated(
                    422,
                    'recurring_document.in_use',
                    'recurring_document.in_use',
                );
            }

            $locked->delete();
        }, 'concurrency.conflict');
    }
}

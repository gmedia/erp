<?php

namespace App\Actions\RecurringDocuments;

use App\Exceptions\ApiErrorException;
use App\Models\RecurringDocument;
use App\Support\Database\TransactionRetrier;

class ChangeRecurringDocumentStatusAction
{
    public function pause(RecurringDocument $document, ?int $userId): RecurringDocument
    {
        return $this->transition(
            $document,
            RecurringDocument::STATUS_ACTIVE,
            RecurringDocument::STATUS_PAUSED,
            $userId,
        );
    }

    public function resume(RecurringDocument $document, ?int $userId): RecurringDocument
    {
        return $this->transition(
            $document,
            RecurringDocument::STATUS_PAUSED,
            RecurringDocument::STATUS_ACTIVE,
            $userId,
        );
    }

    private function transition(
        RecurringDocument $document,
        string $from,
        string $to,
        ?int $userId,
    ): RecurringDocument {
        return TransactionRetrier::run(function () use ($document, $from, $to, $userId): RecurringDocument {
            /** @var RecurringDocument $locked */
            $locked = RecurringDocument::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== $from) {
                throw ApiErrorException::translated(
                    422,
                    'recurring_document.invalid_status',
                    'recurring_document.invalid_status',
                );
            }

            $locked->update([
                'status' => $to,
                'updated_by' => $userId,
            ]);

            return $locked;
        }, 'concurrency.conflict');
    }
}

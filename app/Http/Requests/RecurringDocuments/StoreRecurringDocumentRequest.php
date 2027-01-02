<?php

namespace App\Http\Requests\RecurringDocuments;

class StoreRecurringDocumentRequest extends AbstractRecurringDocumentRequest
{
    protected function usesSometimes(): bool
    {
        return false;
    }
}

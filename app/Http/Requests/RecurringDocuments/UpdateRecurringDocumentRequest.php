<?php

namespace App\Http\Requests\RecurringDocuments;

class UpdateRecurringDocumentRequest extends AbstractRecurringDocumentRequest
{
    protected function usesSometimes(): bool
    {
        return true;
    }
}

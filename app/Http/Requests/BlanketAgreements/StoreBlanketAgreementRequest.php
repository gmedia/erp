<?php

namespace App\Http\Requests\BlanketAgreements;

class StoreBlanketAgreementRequest extends AbstractBlanketAgreementRequest
{
    protected function usesSometimes(): bool
    {
        return false;
    }
}

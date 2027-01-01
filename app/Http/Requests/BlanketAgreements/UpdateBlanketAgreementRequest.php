<?php

namespace App\Http\Requests\BlanketAgreements;

class UpdateBlanketAgreementRequest extends AbstractBlanketAgreementRequest
{
    protected function usesSometimes(): bool
    {
        return true;
    }
}

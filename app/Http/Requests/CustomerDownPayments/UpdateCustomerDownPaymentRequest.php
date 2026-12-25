<?php

namespace App\Http\Requests\CustomerDownPayments;

class UpdateCustomerDownPaymentRequest extends StoreCustomerDownPaymentRequest
{
    protected function usesSometimes(): bool
    {
        return true;
    }
}

<?php

namespace App\Http\Resources\CustomerDownPayments;

use Illuminate\Http\Resources\Json\ResourceCollection;

class CustomerDownPaymentCollection extends ResourceCollection
{
    public $collects = CustomerDownPaymentResource::class;
}

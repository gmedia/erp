<?php

namespace App\Http\Resources\PurchaseRfqs;

use Illuminate\Http\Resources\Json\ResourceCollection;

class PurchaseRfqCollection extends ResourceCollection
{
    public $collects = PurchaseRfqResource::class;
}

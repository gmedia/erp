<?php

namespace App\Http\Resources\CustomerCategories;

use App\Http\Resources\SimpleCrudCollection;

class CustomerCategoryCollection extends SimpleCrudCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = CustomerCategoryResource::class;
}

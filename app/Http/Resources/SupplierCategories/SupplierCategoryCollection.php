<?php

namespace App\Http\Resources\SupplierCategories;

use App\Http\Resources\SimpleCrudCollection;

class SupplierCategoryCollection extends SimpleCrudCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = SupplierCategoryResource::class;
}

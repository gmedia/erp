<?php

namespace App\Http\Resources\Departments;

use App\Http\Resources\SimpleCrudCollection;

class DepartmentCollection extends SimpleCrudCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = DepartmentResource::class;
}

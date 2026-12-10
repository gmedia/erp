<?php

namespace App\Http\Resources\Positions;

use App\Http\Resources\SimpleCrudCollection;

class PositionCollection extends SimpleCrudCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = PositionResource::class;
}

<?php

namespace App\Http\Resources\Reports;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class DemandForecastReportCollection extends ResourceCollection
{
    /**
     * @var class-string
     */
    public $collects = DemandForecastReportResource::class;

    /**
     * @param  array<string, mixed>  $summary
     */
    public function __construct($resource, private readonly array $summary = [])
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(Request $request): array
    {
        return [
            'summary' => $this->summary,
        ];
    }
}

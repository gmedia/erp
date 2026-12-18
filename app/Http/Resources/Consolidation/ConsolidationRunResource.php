<?php

namespace App\Http\Resources\Consolidation;

use App\Models\ConsolidationRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Metadata run konsolidasi (T4D-PR5, #1098). Pemanggil WAJIB eager-load `parentCompany`, `fiscalYear`,
 * dan `reportingCurrency`. Laporan lengkap hanya dilampirkan di endpoint detail.
 *
 * @property ConsolidationRun $resource
 *
 * @mixin ConsolidationRun
 */
class ConsolidationRunResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $run = $this->resource;

        return [
            'id' => $run->id,
            'ulid' => $run->ulid,
            'run_number' => $run->run_number,
            'status' => $run->status,
            'parent_company_id' => $run->parent_company_id,
            'parent_company' => $run->parentCompany->only(['id', 'ulid', 'code', 'name']),
            'fiscal_year_id' => $run->fiscal_year_id,
            'fiscal_year' => $run->fiscalYear->only(['id', 'name']),
            'as_of_date' => $run->as_of_date->toDateString(),
            'reporting_currency_id' => $run->reporting_currency_id,
            'reporting_currency' => $run->reportingCurrency->only(['id', 'code', 'name']),
            'book_code' => $run->book_code ?? 'STATUTORY',
            'summary' => $run->summary_json,
            'notes' => $run->notes,
            'created_by' => $run->created_by,
            'locked_by' => $run->locked_by,
            'locked_at' => $run->locked_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
            'updated_at' => $run->updated_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Resources\Consolidation;

use App\Models\ConsolidationElimination;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Baris eliminasi konsolidasi (T4D-PR5, #1098).
 *
 * @property ConsolidationElimination $resource
 *
 * @mixin ConsolidationElimination
 */
class ConsolidationEliminationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            'id' => $row->id,
            'ulid' => $row->ulid,
            'elimination_type' => $row->elimination_type,
            'source_company_id' => $row->source_company_id,
            'target_company_id' => $row->target_company_id,
            'debit_account_code' => $row->debit_account_code,
            'credit_account_code' => $row->credit_account_code,
            'amount' => $row->amount,
            'description' => $row->description,
            'is_automatic' => $row->is_automatic,
            'created_by' => $row->created_by,
        ];
    }
}

<?php

namespace App\Http\Requests\Consolidation;

use App\Http\Requests\AuthorizedFormRequest;
use App\Services\Consolidation\ConsolidationStatementTable;
use Illuminate\Validation\Rule;

/**
 * Query ekspor laporan konsolidasi (T4D-PR5, #1098): `format` dan `statement` wajib dari daftar tertutup.
 */
class ExportConsolidationRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'format' => ['bail', 'nullable', 'string', Rule::in(['csv', 'xlsx', 'pdf'])],
            'statement' => ['bail', 'nullable', 'string', Rule::in(ConsolidationStatementTable::STATEMENTS)],
        ];
    }
}

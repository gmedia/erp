<?php

namespace App\Http\Requests\DataMigration;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi dry-run satu batch cutover (T7A-PR3, #1589).
 */
class DryRunMigrationBatchRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cutover_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }
}

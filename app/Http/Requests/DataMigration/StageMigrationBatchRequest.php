<?php

namespace App\Http\Requests\DataMigration;

use App\Http\Requests\AuthorizedFormRequest;
use App\Services\DataMigration\MigrationPresetRegistry;
use Illuminate\Validation\Rule;

/**
 * Validasi staging ulang batch cutover (T7A-PR2, #1588).
 *
 * `column_mapping` opsional; bila dikirim akan mengganti mapping tersimpan.
 */
class StageMigrationBatchRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'column_mapping' => ['sometimes', 'nullable', 'array'],
            'column_mapping.*' => ['nullable', 'string', 'max:255'],
            'source_system' => [
                'sometimes',
                'nullable',
                'string',
                'max:40',
                Rule::in(MigrationPresetRegistry::SOURCE_SYSTEMS),
            ],
            'entity_type' => [
                'sometimes',
                'nullable',
                'string',
                'max:60',
                Rule::in(MigrationPresetRegistry::ENTITY_TYPES),
            ],
        ];
    }
}

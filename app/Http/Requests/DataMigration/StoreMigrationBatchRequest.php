<?php

namespace App\Http\Requests\DataMigration;

use App\Http\Requests\AuthorizedFormRequest;
use App\Services\DataMigration\MigrationFileStorage;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Validation\Rule;

/**
 * Validasi pembuatan batch cutover (T7A-PR2, #1588).
 *
 * Berkas hanya diterima lewat token chunk upload `migration_cutover_spreadsheet`;
 * tidak ada field multipart `file` langsung.
 */
class StoreMigrationBatchRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'source_system' => ['required', 'string', 'max:40', Rule::in(MigrationPresetRegistry::SOURCE_SYSTEMS)],
            'entity_type' => ['required', 'string', 'max:60', Rule::in(MigrationPresetRegistry::ENTITY_TYPES)],
            'upload_id' => [
                'required',
                'string',
                new UploadTokenRule(MigrationFileStorage::PURPOSE),
            ],
            'column_mapping' => ['sometimes', 'nullable', 'array'],
            'column_mapping.*' => ['nullable', 'string', 'max:255'],
        ];
    }
}

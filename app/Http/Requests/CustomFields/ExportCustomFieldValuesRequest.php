<?php

namespace App\Http\Requests\CustomFields;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CustomFieldDefinition;
use Illuminate\Validation\Rule;

/**
 * Validasi ekspor nilai field kustom (T6A-PR7, #1419). `entity` wajib dan dibatasi whitelist.
 * `entity_id` opsional: bila ada, hanya record itu yang diekspor.
 */
class ExportCustomFieldValuesRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'entity' => ['required', 'string', Rule::in(CustomFieldDefinition::ENTITIES)],
            'entity_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}

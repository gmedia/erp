<?php

namespace App\Http\Requests\CustomFields;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CustomFieldDefinition;
use Illuminate\Validation\Rule;

/**
 * Validasi ekspor definisi field kustom (T6A-PR7, #1419). Filter `entity` dibatasi whitelist konstanta.
 */
class ExportCustomFieldDefinitionsRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'entity' => ['sometimes', 'nullable', 'string', Rule::in(CustomFieldDefinition::ENTITIES)],
        ];
    }
}

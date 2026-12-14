<?php

namespace App\Http\Requests\CustomFields;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CustomFieldDefinition;
use Illuminate\Validation\Rule;

/**
 * Validasi parameter route `GET /api/custom-field-values/{entity}/{entityId}` (T6A-PR3, #1415).
 *
 * `entity` dibatasi whitelist konstanta (422 bila di luar daftar, sebelum query apa pun). Keberadaan
 * record (404 seragam bila tidak ada / milik perusahaan lain) diperiksa oleh `CustomFieldEntityLocator`.
 */
class IndexCustomFieldValuesRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'entity' => ['required', 'string', Rule::in(CustomFieldDefinition::ENTITIES)],
            'entityId' => ['required', 'integer', 'min:1'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'entityId' => $this->route('entityId'),
            'entity' => $this->route('entity'),
        ]);
    }
}

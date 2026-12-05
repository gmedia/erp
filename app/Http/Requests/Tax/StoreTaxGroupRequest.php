<?php

namespace App\Http\Requests\Tax;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Buat dan ubah grup pajak. Pada update, field memakai `sometimes` (partial PUT) dan kode tetap unik
 * terhadap diri sendiri.
 */
class StoreTaxGroupRequest extends AuthorizedFormRequest
{
    /** @var list<string> */
    public const TAX_CATEGORIES = ['vat', 'withholding', 'composite'];

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $group = $this->route('tax_group');
        $ignoreId = $group?->id;
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');
        $presence = $isUpdate ? 'sometimes' : 'required';

        return [
            'code' => [$presence, 'string', 'max:64', 'unique:tax_groups,code' . ($ignoreId ? ',' . $ignoreId : '')],
            'name' => [$presence, 'string', 'max:150'],
            'tax_category' => [$presence, 'string', 'in:' . implode(',', self::TAX_CATEGORIES)],
            'description' => ['nullable', 'string'],
            'is_active' => [$presence, 'boolean'],
        ];
    }
}

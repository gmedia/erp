<?php

namespace App\Http\Requests\Tax;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasCompanyUniqueRules;

/**
 * Buat dan ubah grup pajak. Pada update, field memakai `sometimes` (partial PUT) dan kode tetap unik
 * terhadap diri sendiri. Kode hanya perlu unik di dalam satu perusahaan.
 */
class StoreTaxGroupRequest extends AuthorizedFormRequest
{
    use HasCompanyUniqueRules;

    /** @var list<string> */
    public const TAX_CATEGORIES = ['vat', 'withholding', 'composite'];

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');
        $presence = $isUpdate ? 'sometimes' : 'required';

        return [
            'code' => [$presence, 'string', 'max:64', $this->uniqueWithinCompany('tax_groups', 'code', $this->route('tax_group'))],
            'name' => [$presence, 'string', 'max:150'],
            'tax_category' => [$presence, 'string', 'in:' . implode(',', self::TAX_CATEGORIES)],
            'description' => ['nullable', 'string'],
            'is_active' => [$presence, 'boolean'],
        ];
    }
}

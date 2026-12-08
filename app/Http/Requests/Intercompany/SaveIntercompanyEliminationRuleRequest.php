<?php

namespace App\Http\Requests\Intercompany;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\IntercompanyEliminationRule;
use Illuminate\Validation\Rule;

/**
 * Validasi aturan eliminasi antar perusahaan (T4D-PR4, #1093). Kunci alami komposit
 * (source_account_code, target_account_code, rule_type) dijaga indeks unik DB; duplikat
 * yang lolos balapan dipetakan ke 422 oleh controller.
 */
class SaveIntercompanyEliminationRuleRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes';

        return [
            'name' => ['bail', $required, 'string', 'max:120'],
            'rule_type' => ['bail', $required, 'string', Rule::in(IntercompanyEliminationRule::RULE_TYPES)],
            'source_account_code' => ['bail', $required, 'string', 'max:30', 'regex:/\A[A-Za-z0-9.\-]+\z/'],
            'target_account_code' => ['bail', $required, 'string', 'max:30', 'regex:/\A[A-Za-z0-9.\-]+\z/'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['bail', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor(true);
    }
}

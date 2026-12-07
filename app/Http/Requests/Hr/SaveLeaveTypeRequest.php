<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\LeaveType;
use Illuminate\Validation\Rule;

/**
 * Validasi jenis cuti store & update (T3A-PR3a, #1046). Update bersifat partial (`sometimes`).
 * Kode unik global; pada update, kode milik record itu sendiri diabaikan.
 */
class SaveLeaveTypeRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate, ?int $ignoreId = null): array
    {
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];
        $optional = $isCreate ? ['sometimes'] : ['sometimes', 'required'];

        $uniqueCode = Rule::unique(LeaveType::class, 'code');

        if ($ignoreId !== null) {
            $uniqueCode = $uniqueCode->ignore($ignoreId);
        }

        return [
            'code' => [...$required, 'string', 'max:32', 'regex:/^[A-Z][A-Z0-9_]*$/', $uniqueCode],
            'name' => [...$required, 'string', 'max:120'],
            'default_days_per_year' => [...$optional, 'numeric', 'min:0', 'max:366', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'is_paid' => [...$optional, 'boolean'],
            'requires_attachment' => [...$optional, 'boolean'],
            'carry_over_max_days' => [...$optional, 'numeric', 'min:0', 'max:366', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'is_active' => [...$optional, 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->isMethod('POST'));
    }
}

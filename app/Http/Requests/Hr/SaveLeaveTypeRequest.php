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
        // `null` eksplisit pada kolom NOT NULL ber-default ditolak (422), bukan SQLSTATE 1048 (500).
        $optional = ['sometimes', 'required'];

        $uniqueCode = Rule::unique(LeaveType::class, 'code');

        if ($ignoreId !== null) {
            $uniqueCode = $uniqueCode->ignore($ignoreId);
        }

        return [
            'code' => ['bail', ...$required, 'string', 'max:32', 'regex:/\A[A-Z][A-Z0-9_]*\z/', $uniqueCode],
            'name' => ['bail', ...$required, 'string', 'max:120'],
            'default_days_per_year' => ['bail', ...$optional, 'numeric', 'min:0', 'max:366', 'regex:/\A\d{1,3}(\.\d{1,2})?\z/'],
            'is_paid' => ['bail', ...$optional, 'boolean'],
            'requires_attachment' => ['bail', ...$optional, 'boolean'],
            'carry_over_max_days' => ['bail', ...$optional, 'numeric', 'min:0', 'max:366', 'regex:/\A\d{1,3}(\.\d{1,2})?\z/'],
            'is_active' => ['bail', ...$optional, 'boolean'],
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

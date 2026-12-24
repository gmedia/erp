<?php

namespace App\Http\Requests\PermissionPresets;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Permission;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi paket izin milik perusahaan aktif (#2039). `is_system` tidak diterima dari klien.
 */
class SavePermissionPresetRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => [
                'bail', 'required', 'string', 'max:64', 'regex:/\A[a-z0-9_]+\z/',
                Rule::unique('permission_presets', 'code')
                    ->where('company_id', app(CompanyScopeResolver::class)->resolve($this))
                    ->ignore($this->route('preset')),
            ],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => [StrictPositiveInt::rule()],
        ];
    }

    /**
     * Satu query untuk semua id; aturan `exists` per baris berarti ratusan query untuk paket besar.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $ids = array_unique(array_map(intval(...), $this->array('permissions')));

                if (Permission::query()->whereKey($ids)->count() !== count($ids)) {
                    $validator->errors()->add('permissions', __('form_validation.permissions_exists'));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.regex' => __('permission_presets.code_format'),
        ];
    }
}

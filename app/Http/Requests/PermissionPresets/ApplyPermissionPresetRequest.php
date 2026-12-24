<?php

namespace App\Http\Requests\PermissionPresets;

use App\Actions\PermissionPresets\ApplyPermissionPresetAction;
use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class ApplyPermissionPresetRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'preset_id' => ['bail', 'required', StrictPositiveInt::rule(), 'exists:permission_presets,id'],
            'mode' => ['required', Rule::in([ApplyPermissionPresetAction::MODE_MERGE, ApplyPermissionPresetAction::MODE_REPLACE])],
        ];
    }
}

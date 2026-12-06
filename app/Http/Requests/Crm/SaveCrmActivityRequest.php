<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CrmActivity;

/**
 * Validasi bersama store & update aktivitas. Subjek (lead/peluang) di-resolve controller dan
 * cabangnya diambil dari subjek (bukan dari payload) agar cabang tidak bisa dipalsukan.
 */
class SaveCrmActivityRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes|required';

        return [
            'subject_type' => $isCreate ? 'required|string|in:lead,opportunity' : 'prohibited',
            'subject_ulid' => $isCreate ? 'required_without:subject_id|string|size:26' : 'prohibited',
            'subject_id' => $isCreate ? 'required_without:subject_ulid|integer|min:1' : 'prohibited',
            'activity_type' => $required . '|string|in:' . implode(',', CrmActivity::TYPES),
            'title' => $required . '|string|max:255',
            'description' => 'nullable|string|max:5000',
            'scheduled_at' => 'nullable|date',
            'status' => ($isCreate ? 'nullable' : 'sometimes|required') . '|string|in:' . implode(',', CrmActivity::STATUSES),
            'assigned_to' => 'nullable|integer|exists:users,id',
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

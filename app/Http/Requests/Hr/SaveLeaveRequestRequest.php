<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadTokenRule;

/**
 * Validasi pengajuan cuti store & update (T3A-PR3a, #1046). Dipakai HR dan ESS.
 *
 * Lampiran dikirim sebagai `attachment_upload_id` (token chunk upload, purpose `leave_attachment`).
 * Rentang tanggal dan setengah hari diperiksa di CreateLeaveRequestAction (kode error stabil).
 */
class SaveLeaveRequestRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];

        return [
            'employee_id' => $isCreate
                ? ['bail', 'required', SaveEmployeeLeaveBalanceRequest::positiveIntRule(), 'exists:employees,id']
                : ['prohibited'],
            'leave_type_id' => ['bail', ...$required, SaveEmployeeLeaveBalanceRequest::positiveIntRule(), 'exists:leave_types,id'],
            'start_date' => ['bail', ...$required, 'date_format:Y-m-d'],
            'end_date' => $isCreate
                ? ['bail', 'nullable', 'date_format:Y-m-d']
                : ['bail', 'sometimes', 'required', 'date_format:Y-m-d'],
            'is_half_day' => ['bail', 'sometimes', 'boolean'],
            'reason' => ['bail', ...$required, 'string', 'max:2000'],
            'attachment_upload_id' => ['bail', 'nullable', 'string', new UploadTokenRule('leave_attachment')],
        ];
    }

    /**
     * Aturan ESS: karyawan pengaju diambil dari sesi, jadi `employee_id` dari klien ditolak.
     *
     * @return array<string, mixed>
     */
    public static function rulesForSelfService(): array
    {
        return array_merge(self::rulesFor(isCreate: true), [
            'employee_id' => ['prohibited'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->isMethod('POST'));
    }
}

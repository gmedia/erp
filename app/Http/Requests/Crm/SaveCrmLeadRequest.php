<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CrmLead;

/**
 * Validasi bersama untuk store & update lead (anti duplikasi aturan, Sonar CPD).
 *
 * `branch_id` wajib pada store; pada update, cabang tidak boleh dipindah (dibuang oleh controller).
 */
class SaveCrmLeadRequest extends AuthorizedFormRequest
{
    /** Status yang boleh diset manual lewat PUT (converted hanya via endpoint convert). */
    private const EDITABLE_STATUSES = [
        CrmLead::STATUS_NEW,
        CrmLead::STATUS_CONTACTED,
        CrmLead::STATUS_QUALIFIED,
        CrmLead::STATUS_DISQUALIFIED,
    ];

    /**
     * Aturan tanpa bergantung pada konteks HTTP, agar controller bisa memanggilnya langsung.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes|required';

        // Kolom NOT NULL (source, estimated_value, currency): null/"" ditolak 422, bukan 500 (1048).
        // `status` pada update: boleh berprogres, tetapi `converted` hanya lewat endpoint convert.
        return [
            // `missing` menolak keberadaan key apa pun (termasuk null/""), agar tidak lolos ke update.
            'lead_number' => $isCreate ? 'nullable|string|max:64|unique:crm_leads,lead_number' : 'missing',
            'branch_id' => $isCreate ? 'required|integer|exists:branches,id' : 'prohibited',
            'owner_id' => 'nullable|integer|exists:users,id',
            'source' => 'sometimes|required|string|in:' . implode(',', CrmLead::SOURCES),
            'company_name' => $required . '|string|max:255',
            'contact_name' => $required . '|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:2000',
            'estimated_value' => 'sometimes|required|numeric|min:0|max:999999999999.99|decimal:0,2',
            'currency' => 'sometimes|required|string|size:3',
            'notes' => 'nullable|string|max:5000',
            'status' => $isCreate ? 'prohibited' : 'sometimes|required|string|in:' . implode(',', self::EDITABLE_STATUSES),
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

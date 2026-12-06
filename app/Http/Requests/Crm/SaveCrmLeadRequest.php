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
    /**
     * Aturan tanpa bergantung pada konteks HTTP, agar controller bisa memanggilnya langsung.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes|required';

        return [
            'lead_number' => 'nullable|string|max:64',
            'branch_id' => $isCreate ? 'required|integer|exists:branches,id' : 'prohibited',
            'owner_id' => 'nullable|integer|exists:users,id',
            'source' => 'nullable|string|in:' . implode(',', CrmLead::SOURCES),
            'company_name' => $required . '|string|max:255',
            'contact_name' => $required . '|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:2000',
            'estimated_value' => 'nullable|numeric|min:0|max:999999999999.99|decimal:0,2',
            'currency' => 'nullable|string|size:3',
            'notes' => 'nullable|string|max:5000',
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
